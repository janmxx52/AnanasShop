<?php

namespace App\Repositories;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class ProductRepository
{
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Product::query()->where('is_active', true)
            ->with(['variants', 'images', 'category', 'brand']);
        $this->applyReviewAggregates($query);
        // Both columns are DECIMAL in MySQL/TiDB, so sorting needs no cast.
        $displayPriceExpression = 'COALESCE(sale_price, base_price)';
        // SQLite's test driver does not retain DECIMAL expression affinity in comparisons.
        $filterPriceExpression = DB::connection()->getDriverName() === 'sqlite'
            ? 'CAST(COALESCE(sale_price, base_price) AS NUMERIC)'
            : $displayPriceExpression;

        if (! empty($filters['q'])) {
            $q = $filters['q'];
            $query->where(function ($qb) use ($q) {
                $qb->where('name', 'like', "%{$q}%")
                    ->orWhere('description', 'like', "%{$q}%");
            });
        }

        if (! empty($filters['category'])) {
            $cat = $filters['category'];
            if (is_numeric($cat)) {
                $query->where('category_id', (int) $cat);
            } else {
                $category = Category::where('slug', $cat)->first();
                if ($category) {
                    $query->where('category_id', $category->id);
                }
            }
        }

        if (! empty($filters['brand'])) {
            $b = $filters['brand'];
            if (is_numeric($b)) {
                $query->where('brand_id', (int) $b);
            } else {
                $brand = Brand::where('slug', $b)->first();
                if ($brand) {
                    $query->where('brand_id', $brand->id);
                }
            }
        }

        if (! empty($filters['size']) || ! empty($filters['color']) || ! empty($filters['in_stock'])) {
            $size = $filters['size'] ?? null;
            $color = $filters['color'] ?? null;
            $inStock = ! empty($filters['in_stock']);

            $query->whereHas('variants', function ($qb) use ($size, $color, $inStock) {
                if ($size) {
                    $qb->where('size', $size);
                }
                if ($color) {
                    $qb->where('color', $color);
                }
                if ($inStock) {
                    $qb->where('stock', '>', 0);
                }
            });
        }

        if (! empty($filters['on_sale'])) {
            $query->whereNotNull('sale_price')->whereColumn('sale_price', '<', 'base_price');
        }

        if (isset($filters['min_price']) && $filters['min_price'] !== '') {
            $query->whereRaw("{$filterPriceExpression} >= ?", [(float) $filters['min_price']]);
        }

        if (isset($filters['max_price']) && $filters['max_price'] !== '') {
            $query->whereRaw("{$filterPriceExpression} <= ?", [(float) $filters['max_price']]);
        }

        $sort = $filters['sort'] ?? null;
        switch ($sort) {
            case 'price_asc':
                $query->orderByRaw("{$displayPriceExpression} asc");
                break;
            case 'price_desc':
                $query->orderByRaw("{$displayPriceExpression} desc");
                break;
            case 'newest':
                $query->orderBy('created_at', 'desc');
                break;
            case 'featured':
                $query->orderBy('is_featured', 'desc')->orderBy('created_at', 'desc');
                break;
            default:
                $query->orderBy('is_featured', 'desc')->orderBy('created_at', 'desc');
                break;
        }

        return $query->paginate($perPage);
    }

    public function findBySlugWithRelations(string $slug): ?Product
    {
        $query = Product::query()
            ->with(['variants', 'images', 'category', 'brand'])
            ->where('slug', $slug);
        $this->applyReviewAggregates($query);

        return $query->first();
    }

    public function findByIdWithRelations(int $id): ?Product
    {
        $query = Product::query()
            ->with(['variants', 'images', 'category', 'brand'])
            ->whereKey($id);
        $this->applyReviewAggregates($query);

        return $query->first();
    }

    private function applyReviewAggregates($query): void
    {
        $query->withAvg([
            'reviews as rating_avg' => function ($reviewQuery) {
                $reviewQuery->where('is_approved', true);
            },
        ], 'rating')->withCount([
            'reviews as review_count' => function ($reviewQuery) {
                $reviewQuery->where('is_approved', true);
            },
        ]);
    }
}
