<?php

namespace App\Services;

use App\Enums\ActionProposal;
use App\Enums\OrderStatus;
use App\Enums\ProposalStatus;
use App\Enums\UserType;
use App\Events\OrderCreated;
use App\Events\OrderUpdated;
use App\Exceptions\ForbiddenActionException;
use App\Http\Resources\OrderProposalResource;
use App\Http\Resources\OrderResource;
use App\Models\Admin;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\Order;
use App\Support\Cache\AppCache;
use App\Traits\HandlesPolicyAuthorization;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderService
{
    use HandlesPolicyAuthorization;

    // TODO : Add all methods for your service here
    public function __construct(
        protected ChatService $chatService,
        protected NotificationService $notificationService,
        protected CustomerAssignmentService $assignmentService
    ) {}

    /**
     * Recupérer toutes commandes liés à l'utilisateur
     */
    public function allOrders($user = null, $perPage = 20, bool $forResource = false)
    {
        /**
         * @var Customer|CompanyMember $user
         */
        [$user, $userType] = UserType::ensureRightUser($user, allowedTypes: ['customer', 'company_member'], message: __('orders.errors.cannot_list'));

        $query = ($userType === 'customer')
            ? $user->orders()
            : $user->company->orders();

        if ($forResource) {
            // $query->with(['customer.city', 'company.city', 'products'])->withCount('proposals');
            $query->withResourceRelations();
        }

        // On recupère les commandes
        $orders = $query->orderBy('created_at', 'desc')->paginate($perPage);

        if ($forResource) {
            // On récupère tous les agents nécessaires pour CETTE requête uniquement
            // On les stocke dans une variable locale pour eviter trop de fetch dans la resource
            $agents = [];
            foreach ($orders as $order) {
                $key = $order->company_id.'-'.$order->customer_id;
                if (! isset($agents[$key])) {
                    $agents[$key] = $this->assignmentService->getAssignedCompanyAgentForCustomer($order->company, $order->customer);
                }

                // On injecte l'agent directement dans l'objet order (attribut temporaire)
                $order->setRelation('preloadedAgent', $agents[$key]);
            }
        }

        return $orders;
    }

    /**
     * Créer une nouvelle commande
     *
     * Cette fonction ne vise pas a décrementer le stock, juste une sorte de reservation (C'est à la validation que la décrémentation est faite)
     *
     * @throws ForbiddenActionException
     */
    public function createOrder(array $data, ?Customer $customer = null): Order
    {
        /**
         * @var Customer $customer
         */
        $customer = UserType::ensureRightUser($customer, 'customer', __('orders.errors.invalid_user'))[0];
        /**
         * @var Company $company
         */
        $company = Company::findOrFail($data['company']);
        $notificationService = $this->notificationService;

        [$chat, $agent] = $this->getChatAgent($customer, $company, __('orders.errors.actions.order'));
        Log::info('Agent and chat', [
            'agent' => $agent,
            'chat' => $chat,
        ]);

        return DB::transaction(function () use ($data, $customer, $company, $agent, $chat, $notificationService) {
            $orderProducts = $data['products'];
            $companyProducts = $company->products()->whereIn('id', collect($orderProducts)->pluck('id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // On s'assure de la validité de tous les produits pour la commande
            foreach ($orderProducts as $p) {
                $product = $companyProducts->get($p['id']);

                // On vérifie que le produit appartient à l'entreprise ciblée
                if (! $product) {
                    throw new ForbiddenActionException(__('orders.errors.product_missing_for_company'));
                }

                // On vérifie qu'il y'a assez en stock pour ce produit
                if ($product->quantity < $p['quantity']) {
                    throw new ForbiddenActionException(__('orders.errors.insufficient_stock', [
                        'name' => $product->name,
                        'available' => $product->quantity,
                    ]));
                }
            }

            // On créé la commande
            $order = $customer->orders()->create([
                'company_id' => $company->id,
                'company_name' => $company->name,
                'customer_fullname' => $customer->fullname,
                'status' => OrderStatus::Pending,
            ]);

            // On rattache la commande aux produits
            $pivotData = collect($orderProducts)->mapWithKeys(function ($p) use ($companyProducts) {
                $product = $companyProducts->get($p['id']);

                return [
                    $product->id => [
                        'quantity' => $p['quantity'],
                        'price_u' => $product->price,
                        'product_name' => $product->name,
                    ],
                ];
            })->toArray();
            $order->products()->attach($pivotData);

            // Add the customer to the company's customers list
            $company->customers()->syncWithoutDetaching([$customer->id]);

            // On charge les relations pour l'évenement
            $order->load(['customer', 'company', 'products', 'orderItems']);
            $order->setRelation('preloadedAgent', $agent);

            DB::afterCommit(function () use ($order, $customer, $agent, $chat, $notificationService) {
                AppCache::flushTags(AppCache::statsTag($order->company_id));
                // On diffuse l'évenement de création
                broadcast(new OrderCreated($order))->toOthers();
                $notificationService->notifyOnOrderSubProcess($order, $customer, $agent, $chat);
            });

            Log::info('Check!', [
                'company_id' => $company->id,
                'customer_id' => $customer->id,
                'order' => Order::query()->where('company_id', $company->id)
                    ->where('customer_id', $customer->id)
                    ->get(),
            ]);

            $orderItems = $order->orderItems->keyBy('product_id');
            // En cas de proposition à la creation
            if (! empty($data['proposal'])) {
                // Transformer la proposition de telle sorte qu'elle contienne pour chaque item de commande : un prix proposé, la quantité donnée dans la commande, et une action "update" comme on est à l'initialisation
                $newProposal = collect($data['proposal'])->map(function ($p) use ($orderItems) {
                    $orderItem = $orderItems->get($p['id']);

                    return [
                        'id' => $orderItem->id,
                        'price_u' => $p['price_u'],
                        'quantity' => $orderItem->quantity,
                        'action' => ActionProposal::Update->value,
                    ];
                })->toArray();

                Log::info('New Proposal', [
                    'proposal' => $newProposal,
                ]);

                app(OrderProposalService::class)->addOrderProposal($order, $newProposal, $customer, withLock: false);
            }

            return $order;
        });
    }

    /**
     * Annuler une commande
     */
    public function cancelOrder(Order|string $order, CompanyMember|Customer|null $user = null): ?Order
    {
        $user = $user ?? Auth::user();
        $user = UserType::ensureRightUser($user, ['customer', 'company_member'], __('orders.errors.cannot_cancel'))[0];
        $notificationService = $this->notificationService;
        $orderId = ($order instanceof Order) ? $order->id : $order;

        return DB::transaction(function () use ($user, $orderId, $notificationService) {
            $order = Order::query()->where('id', $orderId)->lockForUpdate()->first();
            if (! $order) {
                throw new ForbiddenActionException(__('orders.errors.not_found'));
            }

            $this->authorizeDomainAction('cancel', $order, $user);

            [$chat, $agent] = $this->getChatAgent($order->customer, $order->company, __('orders.errors.actions.cancel_order'));
            $this->endWithOrder($order, withTransaction: false);
            $order->transitionTo(OrderStatus::Cancelled);
            $order->load(['company', 'customer', 'products']);
            $order->setRelation('preloadedAgent', $agent);

            DB::afterCommit(function () use ($user, $order, $notificationService, $agent, $chat) {
                AppCache::flushTags(AppCache::statsTag($order->company_id));
                broadcast(new OrderUpdated($order))->toOthers();
                $notificationService->notifyOnOrderSubProcess($order, $user, $agent, $chat);
            });

            return $order;
        });
    }

    /**
     * Valider une commande
     */
    public function validateOrder(Order|string $order, mixed $user = null): ?Order
    {
        $user = $user ?? Auth::user();
        $orderId = ($order instanceof Order) ? $order->id : $order;
        $notificationService = $this->notificationService;

        return DB::transaction(function () use ($orderId, $user, $notificationService) {
            $order = Order::query()->where('id', $orderId)->lockForUpdate()->first();
            if (! $order) {
                throw new ForbiddenActionException(__('orders.errors.not_found'));
            }

            $this->authorizeDomainAction('validate', $order, $user);

            if ($order->proposals()->exists()) {
                throw new ForbiddenActionException(__('orders.errors.already_negotiating'));
            }

            $orderItems = $order->orderItems()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $products = $order->products()->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($orderItems as $item) {
                $product = $products->get($item->product_id);
                if (! $product) {
                    throw new ForbiddenActionException(__('orders.errors.product_no_longer_exists', ['name' => $item->product_name]));
                }
                $product->deductStock($item->quantity);
            }

            $order->transitionTo(OrderStatus::Confirmed);

            DB::afterCommit(function () use ($user, $order, $notificationService) {
                AppCache::flushTags([
                    AppCache::statsTag($order->company_id),
                    AppCache::vitrineTag($order->company_id),
                ]);
                broadcast(new OrderUpdated($order))->toOthers();
                $notificationService->notifyOnOrderSubProcess($order, $user);
            });

            return $order;
        });
    }

    public function endWithOrder(Order|string $order, bool $withTransaction = true)
    {
        $data = UserType::ensureRightUser(allowedTypes: ['company_member', 'customer'], withForbiddenException: false);
        if ($data) {
            $user = $data[0];
        } else {
            return;
        }

        if ($order instanceof Order) {
            $order = $order->id;
        }

        $closure = function () use ($order, $user) {
            $order = Order::query()->where('id', $order)->lockForUpdate()->first();
            if ($order->canBeUpdatedBy($user) && ($order->status === OrderStatus::Pending)) {
                $proposals = $order->proposals()->orderBy('id')->lockForUpdate()->get();
                foreach ($proposals as $proposal) {
                    if ($proposal->status === ProposalStatus::Pending) {
                        // On annule ou on rejete en fonction qu'il soit initiateur ou pas
                        if (($proposal->initiator_id === $user->id) && ($proposal->initiator_type === get_class($user))) {
                            app(OrderProposalService::class)->cancelOrderProposal($proposal, withNotification: false, withLock: false, withTransaction: false);
                        } else {
                            app(OrderProposalService::class)->rejectOrderProposal($proposal, withNotification: false, withLock: false, withTransaction: false);
                        }
                    }
                }
            }
        };
        if ($withTransaction) {
            return DB::transaction($closure);
        }
        $closure();
    }

    public function getChatAgent(Customer $customer, Company $company, ?string $action = null): array
    {
        $action ??= __('orders.errors.actions.default');
        [$chat, $agent] = $this->chatService->getOrCreateCustomerServiceCompanyChat($customer, $company, returnWithAgent: true);

        if (! $chat || ! $agent) {
            throw new ForbiddenActionException(__('orders.errors.no_chat_channel', ['action' => $action]));
        }

        return [$chat, $agent];
    }

    /**
     * Load a single order with its items, assigned agent, bill, and proposals after policy check.
     *
     * @return array{order: array<string, mixed>, proposals: array<int, array<string, mixed>>}
     */
    public function getOrderDetail(Order $order, Admin|CompanyMember|Customer $user): array
    {
        $this->authorizeDomainAction('view', $order, $user);

        $order->forResource();
        $agent = $this->assignmentService->getAssignedCompanyAgentForCustomer($order->company, $order->customer);
        $order->setRelation('preloadedAgent', $agent);

        $proposals = $order->proposals()
            ->withResourceRelations()
            ->orderByDesc('created_at')
            ->get();

        return [
            'order' => (new OrderResource($order))->resolve(),
            'proposals' => OrderProposalResource::collection($proposals)->resolve(),
        ];
    }
}
