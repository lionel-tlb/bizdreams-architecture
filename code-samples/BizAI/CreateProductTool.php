<?php

namespace App\Ai\Tools;

use App\Models\Admin;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Services\CrudArticleService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class CreateProductTool implements Tool
{
    public function __construct(
        public ?object $user = null,
        protected ?CrudArticleService $crudService = null
    ) {
        $this->user ??= auth()->user();
        $this->crudService ??= app(CrudArticleService::class);
    }

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): Stringable|string
    {
        return 'Creates a new physical product in the company catalog. Internal company members and administrators only.';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The name of the product')->required(),
            'price' => $schema->number()->description('The unit price of the product in FCFA')->required(),
            'description' => $schema->string()->description('Detailed product description')->nullable(),
            'quantity' => $schema->integer()->description('Available stock quantity (minimum 1, default 1)')->nullable(),
            'image_url' => $schema->string()->description('Image URL or attachment storage path for the product (HTTP/HTTPS URL or /storage/... path)')->nullable(),
            'category_id' => $schema->string()->description('UUID of the product category. Falls back to company category if omitted.')->nullable(),
            'company_id' => $schema->string()->description('UUID of the company. Required if user is an Administrator, otherwise optional.')->nullable(),
        ];
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        $user = $this->user ?? auth()->user();

        if (! $user instanceof CompanyMember && ! $user instanceof Admin) {
            return json_encode([
                'success' => false,
                'error' => 'Permission denied: Only internal company members or administrators can add products to the catalog.',
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:1000'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'image_url' => ['nullable', 'string', 'max:2048'],
            'category_id' => ['nullable', 'string'],
            'company_id' => ['nullable', 'string'],
        ]);

        if ($user instanceof CompanyMember) {
            $company = $user->company;
            $member = $user;
        } else {
            // Admin user
            $companyId = $validated['company_id'] ?? null;
            $company = $companyId ? Company::find($companyId) : null;
            if (! $company) {
                return json_encode([
                    'success' => false,
                    'error' => 'A valid company_id is required when creating a product as an administrator.',
                ]);
            }
            $member = $company->members()->first();
            if (! $member) {
                return json_encode([
                    'success' => false,
                    'error' => "Cannot create product: Company '{$company->name}' has no active company members.",
                ]);
            }
        }

        $categoryId = $validated['category_id'] ?? $company->category_id ?? Category::first()?->id;

        try {
            $product = $this->crudService->createProduct([
                'name' => $validated['name'],
                'description' => ! empty($validated['description']) ? $validated['description'] : $validated['name'],
                'price' => (float) $validated['price'],
                'quantity' => isset($validated['quantity']) ? (int) $validated['quantity'] : 1,
                'category' => $categoryId,
                'image' => $validated['image_url'] ?? null,
            ], null, $member);

            return json_encode([
                'success' => true,
                'message' => "Produit '{$product->name}' créé avec succès dans le catalogue de {$company->name}.",
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => (float) $product->price,
                    'quantity' => (int) $product->quantity,
                    'image' => $product->image,
                    'category' => $product->category?->name,
                ],
                'confirmation_card' => [
                    'type' => 'product',
                    'id' => $product->id,
                    'title' => $product->name,
                    'subtitle' => number_format((float) $product->price, 0, ',', ' ')." FCFA • Stock: {$product->quantity}",
                    'status' => 'Actif',
                    'url' => route('company.vitrine'),
                ],
            ]);
        } catch (\Throwable $e) {
            return json_encode([
                'success' => false,
                'error' => 'Failed to create product: '.$e->getMessage(),
            ]);
        }
    }
}
