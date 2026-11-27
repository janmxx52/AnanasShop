<?php

namespace App\Services\Chatbot;

use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Repositories\ProductRepository;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ChatbotToolDispatcher
{
    public function __construct(private readonly ProductRepository $products) {}

    public function functionDeclarations(): array
    {
        return [
            $this->functionDefinition('search_products', 'Tìm sản phẩm đang hoạt động theo tiêu chí khách cung cấp.', [
                'keyword' => ['type' => 'STRING'],
                'category' => ['type' => 'STRING'],
                'color' => ['type' => 'STRING'],
                'size' => ['type' => 'STRING'],
                'min_price' => ['type' => 'NUMBER'],
                'max_price' => ['type' => 'NUMBER'],
                'on_sale' => ['type' => 'BOOLEAN'],
                'in_stock' => ['type' => 'BOOLEAN'],
                'sort_by' => ['type' => 'STRING', 'enum' => ['price_asc', 'price_desc', 'newest', 'featured']],
                'limit' => ['type' => 'INTEGER'],
            ], []),
            $this->functionDefinition('get_product_details', 'Lấy thông tin chi tiết sản phẩm theo slug hoặc ID.', [
                'identifier' => ['type' => 'STRING'],
            ], ['identifier']),
            $this->functionDefinition('compare_products', 'So sánh từ hai đến ba sản phẩm có thật theo slug hoặc ID.', [
                'identifiers' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING'], 'minItems' => 2, 'maxItems' => 3],
            ], ['identifiers']),
            $this->functionDefinition('check_product_stock', 'Kiểm tra tồn kho thực tế của sản phẩm, tùy chọn theo size và màu.', [
                'identifier' => ['type' => 'STRING'], 'size' => ['type' => 'STRING'], 'color' => ['type' => 'STRING'],
            ], ['identifier']),
            $this->functionDefinition('get_store_information', 'Lấy chính sách và thông tin cửa hàng đã được xác minh.', [], []),
        ];
    }

    public function dispatch(string $name, array $arguments): array
    {
        $arguments = $this->validateArguments($name, $arguments);

        return match ($name) {
            'search_products' => $this->searchProducts($arguments),
            'get_product_details' => $this->productDetails($arguments),
            'compare_products' => $this->compareProducts($arguments),
            'check_product_stock' => $this->checkStock($arguments),
            'get_store_information' => ['information' => config('chatbot.store_information', [])],
            default => throw ValidationException::withMessages(['tool' => ['Công cụ không được hỗ trợ.']]),
        };
    }

    private function validateArguments(string $name, array $arguments): array
    {
        $rules = match ($name) {
            'search_products' => [
                'keyword' => ['nullable', 'string', 'max:255'],
                'category' => ['nullable', 'string', 'max:100'],
                'color' => ['nullable', 'string', 'max:50'],
                'size' => ['nullable', 'string', 'max:20'],
                'min_price' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
                'max_price' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
                'on_sale' => ['nullable', 'boolean'],
                'in_stock' => ['nullable', 'boolean'],
                'sort_by' => ['nullable', 'in:price_asc,price_desc,newest,featured'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:8'],
            ],
            'get_product_details' => ['identifier' => ['required', 'string', 'max:255']],
            'compare_products' => [
                'identifiers' => ['required', 'array', 'min:2', 'max:3'],
                'identifiers.*' => ['required', 'string', 'max:255'],
            ],
            'check_product_stock' => [
                'identifier' => ['required', 'string', 'max:255'],
                'size' => ['nullable', 'string', 'max:20'],
                'color' => ['nullable', 'string', 'max:50'],
            ],
            'get_store_information' => [],
            default => throw ValidationException::withMessages(['tool' => ['Công cụ không được hỗ trợ.']]),
        };

        if (array_diff(array_keys($arguments), array_keys($rules))) {
            throw ValidationException::withMessages(['arguments' => ['Tham số công cụ không hợp lệ.']]);
        }

        $validator = Validator::make($arguments, $rules);
        if ($validator->fails()) {
            throw ValidationException::withMessages(['arguments' => ['Tham số công cụ không hợp lệ.']]);
        }

        return $validator->validated();
    }

    private function searchProducts(array $arguments): array
    {
        $category = $arguments['category'] ?? null;
        if ($category !== null) {
            $categoryQuery = Category::query()->where('is_active', true);
            $categoryRecord = ctype_digit($category)
                ? $categoryQuery->whereKey((int) $category)->first()
                : $categoryQuery->where(function ($query) use ($category) {
                    $query->where('slug', $category)->orWhere('name', $category);
                })->first();

            if (! $categoryRecord) {
                return ['products' => [], 'total_matches' => 0];
            }
            $category = (string) $categoryRecord->id;
        }

        $filters = array_filter([
            'q' => $arguments['keyword'] ?? null,
            'category' => $category,
            'color' => $arguments['color'] ?? null,
            'size' => $arguments['size'] ?? null,
            'min_price' => $arguments['min_price'] ?? null,
            'max_price' => $arguments['max_price'] ?? null,
            'on_sale' => $arguments['on_sale'] ?? false,
            'in_stock' => $arguments['in_stock'] ?? false,
            'sort' => $arguments['sort_by'] ?? null,
        ], fn ($value) => $value !== null && $value !== false && $value !== '');

        $limit = min(8, max(1, (int) ($arguments['limit'] ?? 5)));
        $results = $this->products->paginate($filters, $limit);
        $items = collect($results->items());

        return [
            'products' => $items->map(fn ($product) => $this->productData($product))->values()->all(),
            'total_matches' => $results->total(),
        ];
    }

    private function productDetails(array $arguments): array
    {
        $product = $this->findProduct($arguments['identifier'] ?? '');

        return ['product' => $product ? $this->productData($product) : null];
    }

    private function compareProducts(array $arguments): array
    {
        $identifiers = array_slice(array_values(array_unique($arguments['identifiers'] ?? [])), 0, 3);
        $products = [];
        foreach ($identifiers as $identifier) {
            $product = $this->findProduct($identifier);
            if ($product) {
                $products[] = $this->productData($product);
            }
        }

        return ['products' => $products];
    }

    private function checkStock(array $arguments): array
    {
        $product = $this->findProduct($arguments['identifier'] ?? '');
        if (! $product) {
            return ['product' => null, 'variants' => []];
        }

        $variants = $product->variants->filter(function ($variant) use ($arguments) {
            return (! isset($arguments['size']) || $arguments['size'] === $variant->size)
                && (! isset($arguments['color']) || $arguments['color'] === $variant->color);
        })->map(fn ($variant) => [
            'size' => $variant->size,
            'color' => $variant->color,
            'stock' => (int) $variant->stock,
            'available' => $variant->stock > 0,
        ])->values()->all();

        return ['product' => ['id' => $product->id, 'name' => $product->name, 'slug' => $product->slug], 'variants' => $variants];
    }

    private function findProduct(string $identifier): ?Product
    {
        if ($identifier === '') {
            return null;
        }

        $product = ctype_digit($identifier)
            ? $this->products->findByIdWithRelations((int) $identifier)
            : $this->products->findBySlugWithRelations($identifier);

        return $product && $product->is_active ? $product : null;
    }

    private function productData(Product $product): array
    {
        $data = (new ProductResource($product))->resolve();
        $data['description'] = $data['description'] === null ? null : mb_substr($data['description'], 0, 600);
        $data['variants'] = collect($data['variants'] ?? [])->take(30)->values()->all();
        $data['images'] = collect($data['images'] ?? [])->take(2)->values()->all();

        return $data;
    }

    private function functionDefinition(string $name, string $description, array $properties, array $required): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'parameters' => [
                'type' => 'OBJECT',
                // An empty PHP array encodes to JSON [], but Gemini requires a JSON object here.
                'properties' => (object) $properties,
                'required' => $required,
            ],
        ];
    }
}
