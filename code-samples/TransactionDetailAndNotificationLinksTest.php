<?php

use App\Enums\ChatType;
use App\Enums\CompanyMemberRole;
use App\Enums\NotificationAction;
use App\Enums\OrderStatus;
use App\Enums\ProposalStatus;
use App\Enums\ServiceDuration;
use App\Enums\SubscriptionStatus;
use App\Models\Category;
use App\Models\Chat;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderProposal;
use App\Models\Product;
use App\Models\Project;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\SubscriptionProposal;
use App\Models\Team;
use App\Services\NotificationService;
use Inertia\Testing\AssertableInertia as Assert;

test('customer and authorized company member can view order detail and highlight proposal', function () {
    $company = Company::factory()->create();
    $member = CompanyMember::factory()->create([
        'company_id' => $company->id,
        'role' => CompanyMemberRole::Admin,
    ]);
    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();
    $otherCompany = Company::factory()->create();
    $otherMember = CompanyMember::factory()->create(['company_id' => $otherCompany->id]);
    $category = Category::first() ?? Category::forceCreate(['name' => 'General']);

    $product = Product::factory()->create([
        'company_id' => $company->id,
        'category_id' => $category->id,
        'price' => 2500,
        'quantity' => 10,
    ]);

    $order = Order::create([
        'company_id' => $company->id,
        'company_name' => $company->name,
        'customer_id' => $customer->id,
        'customer_fullname' => $customer->fullname,
        'status' => OrderStatus::Pending,
        'total' => 5000,
    ]);
    $order->products()->attach([
        $product->id => [
            'quantity' => 2,
            'price_u' => 2500,
            'product_name' => $product->name,
        ],
    ]);

    $proposal = OrderProposal::create([
        'order_id' => $order->id,
        'initiator_id' => $customer->id,
        'initiator_type' => Customer::class,
        'initiator_fullname' => $customer->fullname,
        'status' => ProposalStatus::Pending,
    ]);

    $this->actingAs($customer, 'customer')
        ->get(route('customer.transactions.orders.show', ['order' => $order->id, 'proposal' => $proposal->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('transactions/OrderDetail')
            ->where('order.id', $order->id)
            ->where('highlightProposalId', $proposal->id)
            ->has('proposals', 1)
        );

    $this->actingAs($member, 'company_member')
        ->get(route('company.transactions.orders.show', ['order' => $order->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('transactions/OrderDetail')
            ->where('order.id', $order->id)
        );

    $this->actingAs($otherCustomer, 'customer')
        ->get(route('customer.transactions.orders.show', ['order' => $order->id]))
        ->assertForbidden();

    $this->actingAs($otherMember, 'company_member')
        ->get(route('company.transactions.orders.show', ['order' => $order->id]))
        ->assertForbidden();

    $this->actingAs($customer, 'customer')
        ->get('/bizspace/customer/transactions/orders/00000000-0000-0000-0000-000000000000')
        ->assertNotFound();
});

test('customer and authorized company member can view subscription detail and highlight proposal', function () {
    $company = Company::factory()->create();
    $member = CompanyMember::factory()->create([
        'company_id' => $company->id,
        'role' => CompanyMemberRole::Admin,
    ]);
    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();
    $category = Category::first() ?? Category::forceCreate(['name' => 'Services']);

    $service = Service::factory()->create([
        'company_id' => $company->id,
        'category_id' => $category->id,
        'duration' => ServiceDuration::Month,
        'price' => 15000,
    ]);

    $subscription = Subscription::create([
        'customer_id' => $customer->id,
        'customer_fullname' => $customer->fullname,
        'service_id' => $service->id,
        'service_name' => $service->name,
        'company_id' => $company->id,
        'company_name' => $company->name,
        'quantity' => 2,
        'price_u' => 15000,
        'price_t' => 30000,
        'status' => SubscriptionStatus::Pending,
    ]);

    $proposal = SubscriptionProposal::create([
        'subscription_id' => $subscription->id,
        'quantity' => 3,
        'price' => 14000,
        'status' => ProposalStatus::Pending,
        'initiator_type' => Customer::class,
        'initiator_id' => $customer->id,
        'initiator_fullname' => $customer->fullname,
    ]);

    $this->actingAs($customer, 'customer')
        ->get(route('customer.transactions.subscriptions.show', ['subscription' => $subscription->id, 'proposal' => $proposal->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('transactions/SubscriptionDetail')
            ->where('subscription.id', $subscription->id)
            ->where('highlightProposalId', $proposal->id)
            ->has('proposals', 1)
        );

    $this->actingAs($member, 'company_member')
        ->get(route('company.transactions.subscriptions.show', ['subscription' => $subscription->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('transactions/SubscriptionDetail')
            ->where('subscription.id', $subscription->id)
        );

    $this->actingAs($otherCustomer, 'customer')
        ->get(route('customer.transactions.subscriptions.show', ['subscription' => $subscription->id]))
        ->assertForbidden();
});

test('all notification link actions resolve to valid non-404 routes for customer and company member', function () {
    $company = Company::factory()->create();
    $member = CompanyMember::factory()->create([
        'company_id' => $company->id,
        'role' => CompanyMemberRole::Admin,
    ]);
    $customer = Customer::factory()->create();
    $category = Category::first() ?? Category::forceCreate(['name' => 'General']);
    $service = Service::factory()->create([
        'company_id' => $company->id,
        'category_id' => $category->id,
        'duration' => ServiceDuration::Month,
    ]);

    $order = Order::create([
        'company_id' => $company->id,
        'company_name' => $company->name,
        'customer_id' => $customer->id,
        'customer_fullname' => $customer->fullname,
        'status' => OrderStatus::Pending,
        'total' => 1000,
    ]);

    $orderProposal = OrderProposal::create([
        'order_id' => $order->id,
        'initiator_id' => $customer->id,
        'initiator_type' => Customer::class,
        'initiator_fullname' => $customer->fullname,
        'status' => ProposalStatus::Pending,
    ]);

    $subscription = Subscription::create([
        'customer_id' => $customer->id,
        'customer_fullname' => $customer->fullname,
        'service_id' => $service->id,
        'service_name' => $service->name,
        'company_id' => $company->id,
        'company_name' => $company->name,
        'quantity' => 1,
        'price_u' => 1000,
        'price_t' => 1000,
        'status' => SubscriptionStatus::Pending,
    ]);

    $subProposal = SubscriptionProposal::create([
        'subscription_id' => $subscription->id,
        'quantity' => 1,
        'price' => 900,
        'status' => ProposalStatus::Pending,
        'initiator_type' => Customer::class,
        'initiator_id' => $customer->id,
        'initiator_fullname' => $customer->fullname,
    ]);

    $chat = Chat::create([
        'type' => ChatType::Private->value,
        'initiator_id' => $customer->id,
        'initiator_type' => Customer::class,
        'initiator_fullname' => $customer->fullname,
        'company_id' => $company->id,
    ]);
    $chat->chatParticipants()->create([
        'participant_id' => $customer->id,
        'participant_type' => Customer::class,
        'participant_fullname' => $customer->fullname,
    ]);
    $chat->chatParticipants()->create([
        'participant_id' => $member->id,
        'participant_type' => CompanyMember::class,
        'participant_fullname' => $member->fullname,
    ]);

    $project = Project::factory()->create(['company_id' => $company->id, 'customer_id' => $customer->id]);
    $team = Team::factory()->create(['company_id' => $company->id]);

    $notificationService = app(NotificationService::class);
    $method = new ReflectionMethod($notificationService, 'resolveAction');
    $method->setAccessible(true);

    $customerUrls = [
        $method->invoke($notificationService, NotificationAction::Chat, $chat, 'customer')['value'],
        $method->invoke($notificationService, NotificationAction::ViewOrder, $order, 'customer')['value'],
        $method->invoke($notificationService, NotificationAction::ViewSubscription, $subscription, 'customer')['value'],
        $method->invoke($notificationService, NotificationAction::ViewOrderProposal, $orderProposal, 'customer')['value'],
        $method->invoke($notificationService, NotificationAction::ViewSubscriptionProposal, $subProposal, 'customer')['value'],
        "/bizspace/customer/projects/{$project->id}",
        '/bizspace/customer/chats',
        '/bizspace/customer/transactions',
    ];

    foreach ($customerUrls as $url) {
        $this->actingAs($customer, 'customer')->get($url)->assertOk();
    }

    auth('customer')->logout();

    $companyUrls = [
        $method->invoke($notificationService, NotificationAction::Chat, $chat, 'company')['value'],
        $method->invoke($notificationService, NotificationAction::ViewOrder, $order, 'company')['value'],
        $method->invoke($notificationService, NotificationAction::ViewSubscription, $subscription, 'company')['value'],
        $method->invoke($notificationService, NotificationAction::ViewOrderProposal, $orderProposal, 'company')['value'],
        $method->invoke($notificationService, NotificationAction::ViewSubscriptionProposal, $subProposal, 'company')['value'],
        "/bizspace/company/my-company/projects/{$project->id}",
        "/bizspace/company/my-company/teams/{$team->id}",
        '/bizspace/company/chats',
        '/bizspace/company/transactions',
        '/bizspace/company/vitrine',
    ];

    foreach ($companyUrls as $url) {
        $this->actingAs($member, 'company_member')->get($url)->assertOk();
    }
});
