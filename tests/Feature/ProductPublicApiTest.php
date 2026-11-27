<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductPublicApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_returns_only_active_products_and_excludes_inactive_and_soft_deleted()
    {
        $active = Product::factory()->create(['is_active' => true]);
        $inactive = Product::factory()->create(['is_active' => false]);
        $deleted = Product::factory()->create(['is_active' => true]);
        $deleted->delete();

        $resp = $this->getJson('/api/products');
        $resp->assertStatus(200);

        $data = $resp->json('data');
        $slugs = array_column($data, 'slug');

        $this->assertContains($active->slug, $slugs);
        $this->assertNotContains($inactive->slug, $slugs);
        $this->assertNotContains($deleted->slug, $slugs);
    }

    public function test_search_by_name_returns_matching_product()
    {
        $match = Product::factory()->create(['name' => 'UniqueProductSearchName', 'is_active' => true]);
        $other = Product::factory()->create(['is_active' => true]);

        $resp = $this->getJson('/api/products?q=UniqueProductSearchName');
        $resp->assertStatus(200);
        $data = $resp->json('data');

        $this->assertCount(1, $data);
        $this->assertEquals($match->slug, $data[0]['slug']);
    }

    public function test_filter_by_category()
    {
        $cat = Category::factory()->create(['slug' => 'cat-test']);
        $in = Product::factory()->for($cat)->create(['is_active' => true]);
        $out = Product::factory()->create(['is_active' => true]);

        $resp = $this->getJson('/api/products?category=cat-test');
        $resp->assertStatus(200);

        $data = $resp->json('data');
        $this->assertTrue(collect($data)->pluck('slug')->contains($in->slug));
        $this->assertFalse(collect($data)->pluck('slug')->contains($out->slug));
    }

    public function test_filter_by_brand()
    {
        $brand = Brand::factory()->create(['slug' => 'brand-test']);
        $in = Product::factory()->for($brand)->create(['is_active' => true]);
        $out = Product::factory()->create(['is_active' => true]);

        $resp = $this->getJson('/api/products?brand=brand-test');
        $resp->assertStatus(200);

        $data = $resp->json('data');
        $this->assertTrue(collect($data)->pluck('slug')->contains($in->slug));
        $this->assertFalse(collect($data)->pluck('slug')->contains($out->slug));
    }

    public function test_filter_by_size()
    {
        $p1 = Product::factory()->create(['is_active' => true]);
        ProductVariant::factory()->for($p1)->create(['size' => 'M', 'stock' => 5]);

        $p2 = Product::factory()->create(['is_active' => true]);
        ProductVariant::factory()->for($p2)->create(['size' => 'L', 'stock' => 5]);

        $resp = $this->getJson('/api/products?size=M');
        $resp->assertStatus(200);

        $data = $resp->json('data');
        $this->assertTrue(collect($data)->pluck('slug')->contains($p1->slug));
        $this->assertFalse(collect($data)->pluck('slug')->contains($p2->slug));
    }

    public function test_filter_by_color()
    {
        $p1 = Product::factory()->create(['is_active' => true]);
        ProductVariant::factory()->for($p1)->create(['color' => 'Red', 'stock' => 3]);

        $p2 = Product::factory()->create(['is_active' => true]);
        ProductVariant::factory()->for($p2)->create(['color' => 'Blue', 'stock' => 3]);

        $resp = $this->getJson('/api/products?color=Red');
        $resp->assertStatus(200);

        $data = $resp->json('data');
        $this->assertTrue(collect($data)->pluck('slug')->contains($p1->slug));
        $this->assertFalse(collect($data)->pluck('slug')->contains($p2->slug));
    }

    public function test_filter_by_min_max_price()
    {
        $cheap = Product::factory()->create([
            'base_price' => 1000,
            'sale_price' => null,
            'is_active' => true,
        ]);
        $exp = Product::factory()->create([
            'base_price' => 5000,
            'sale_price' => null,
            'is_active' => true,
        ]);

        $resp = $this->getJson('/api/products?min_price=2000');
        $resp->assertStatus(200);
        $data = $resp->json('data');
        $this->assertTrue(collect($data)->pluck('slug')->contains($exp->slug));
        $this->assertFalse(collect($data)->pluck('slug')->contains($cheap->slug));
    }

    public function test_sort_newest_and_price_orders()
    {
        $old = Product::factory()->create(['created_at' => Carbon::now()->subDays(5), 'is_active' => true]);
        $new = Product::factory()->create(['created_at' => Carbon::now(), 'is_active' => true]);

        $resp = $this->getJson('/api/products?sort=newest');
        $resp->assertStatus(200);
        $this->assertEquals($new->slug, $resp->json('data')[0]['slug']);

        // Create two products with extreme prices to assert ordering deterministically
        $pLow = Product::factory()->create([
            'base_price' => 1,
            'sale_price' => null,
            'is_active' => true,
        ]);
        $pHigh = Product::factory()->create([
            'base_price' => 99999999,
            'sale_price' => null,
            'is_active' => true,
        ]);

        $respAsc = $this->getJson('/api/products?sort=price_asc');
        $respAsc->assertStatus(200);
        $this->assertEquals($pLow->slug, $respAsc->json('data')[0]['slug']);

        $respDesc = $this->getJson('/api/products?sort=price_desc');
        $respDesc->assertStatus(200);
        $this->assertEquals($pHigh->slug, $respDesc->json('data')[0]['slug']);
    }

    public function test_show_returns_product_detail_and_404_on_inactive_or_missing()
    {
        $product = Product::factory()->create(['is_active' => true]);
        ProductVariant::factory()->for($product)->create(['size' => 'M', 'color' => 'Black']);
        ProductImage::factory()->for($product)->create(['is_primary' => true]);

        $resp = $this->getJson('/api/products/'.$product->slug);
        $resp->assertStatus(200);
        $body = $resp->json();
        if (array_key_exists('data', $body)) {
            $this->assertArrayHasKey('id', $body['data']);
            $this->assertArrayHasKey('variants', $body['data']);
            $this->assertArrayHasKey('images', $body['data']);
        } else {
            $this->assertArrayHasKey('id', $body);
            $this->assertArrayHasKey('variants', $body);
            $this->assertArrayHasKey('images', $body);
        }

        $inactive = Product::factory()->create(['is_active' => false]);
        $this->getJson('/api/products/'.$inactive->slug)->assertStatus(404);

        $this->getJson('/api/products/non-existent-slug')->assertStatus(404);
    }

    public function test_product_detail_and_list_variant_price_use_sale_price_when_available()
    {
        $product = Product::factory()->create([
            'base_price' => 120000,
            'sale_price' => 100000,
            'is_active' => true,
        ]);

        ProductVariant::factory()->for($product)->create([
            'price_adjustment' => 5000,
            'stock' => 10,
        ]);

        $expectedPrice = 105000.0;

        $detailResponse = $this->getJson('/api/products/'.$product->slug);
        $detailResponse->assertStatus(200);
        $this->assertEquals($expectedPrice, (float) $detailResponse->json('data.variants.0.price'));

        $listResponse = $this->getJson('/api/products');
        $listResponse->assertStatus(200);

        $listed = collect($listResponse->json('data'))->firstWhere('slug', $product->slug);
        $this->assertNotNull($listed);
        $this->assertSame($expectedPrice, (float) $listed['variants'][0]['price']);
    }

    public function test_price_filter_and_sort_use_product_display_price()
    {
        $saleProduct = Product::factory()->create([
            'base_price' => 1000,
            'sale_price' => 100,
            'is_active' => true,
        ]);
        $regularProduct = Product::factory()->create([
            'base_price' => 200,
            'sale_price' => null,
            'is_active' => true,
        ]);

        $filterResponse = $this->getJson('/api/products?min_price=150');
        $filterResponse->assertStatus(200);
        $filteredSlugs = collect($filterResponse->json('data'))->pluck('slug')->all();

        $this->assertContains($regularProduct->slug, $filteredSlugs);
        $this->assertNotContains($saleProduct->slug, $filteredSlugs);

        $sortResponse = $this->getJson('/api/products?sort=price_asc');
        $sortResponse->assertStatus(200);
        $sortedSlugs = collect($sortResponse->json('data'))->pluck('slug')->all();

        $saleIndex = array_search($saleProduct->slug, $sortedSlugs, true);
        $regularIndex = array_search($regularProduct->slug, $sortedSlugs, true);

        $this->assertIsInt($saleIndex);
        $this->assertIsInt($regularIndex);
        $this->assertTrue($saleIndex < $regularIndex);
    }

    public function test_price_sorting_is_numeric_and_preserves_pagination_and_product_resource_data()
    {
        $products = collect([
            Product::factory()->create(['name' => 'Sale Low', 'base_price' => 100, 'sale_price' => 50, 'is_active' => true]),
            Product::factory()->create(['name' => 'Regular Mid', 'base_price' => 100, 'sale_price' => null, 'is_active' => true]),
            Product::factory()->create(['name' => 'Sale High', 'base_price' => 300, 'sale_price' => 250, 'is_active' => true]),
            Product::factory()->create(['name' => 'Regular High', 'base_price' => 400, 'sale_price' => null, 'is_featured' => true, 'is_active' => true]),
        ]);
        $productQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$productQueries) {
            if (str_contains(strtolower($query->sql), 'from "products"')
                && str_contains(strtolower($query->sql), 'order by')) {
                $productQueries[] = strtolower($query->sql);
            }
        });

        $ascPageOne = $this->getJson('/api/products?sort=price_asc&per_page=2&page=1')->assertOk();
        $ascPageTwo = $this->getJson('/api/products?sort=price_asc&per_page=2&page=2')->assertOk();
        $descPageOne = $this->getJson('/api/products?sort=price_desc&per_page=2&page=1')->assertOk();
        $descPageTwo = $this->getJson('/api/products?sort=price_desc&per_page=2&page=2')->assertOk();
        $featured = $this->getJson('/api/products?sort=featured&per_page=2')->assertOk();
        $newest = $this->getJson('/api/products?sort=newest&per_page=2')->assertOk();

        $ascendingSlugs = array_merge(
            array_column($ascPageOne->json('data'), 'slug'),
            array_column($ascPageTwo->json('data'), 'slug')
        );
        $descendingSlugs = array_merge(
            array_column($descPageOne->json('data'), 'slug'),
            array_column($descPageTwo->json('data'), 'slug')
        );
        $this->assertSame($products->pluck('slug')->all(), $ascendingSlugs);
        $this->assertSame($products->pluck('slug')->reverse()->values()->all(), $descendingSlugs);
        $this->assertSame(2, $ascPageOne->json('meta.per_page'));
        $this->assertSame(2, $ascPageTwo->json('meta.current_page'));
        $this->assertSame('Regular High', $featured->json('data.0.name'));
        $this->assertSame(200, $newest->status());
        $this->assertArrayHasKey('rating_avg', $ascPageOne->json('data.0'));
        $this->assertArrayHasKey('review_count', $ascPageOne->json('data.0'));
        $this->assertArrayHasKey('variants', $ascPageOne->json('data.0'));
        $this->assertArrayHasKey('images', $ascPageOne->json('data.0'));

        $this->assertNotEmpty($productQueries);
        foreach ($productQueries as $sql) {
            $this->assertStringNotContainsString('cast(', $sql);
        }
        $this->assertStringContainsString('coalesce(sale_price, base_price) asc', $productQueries[0]);
        $this->assertStringContainsString('coalesce(sale_price, base_price) desc', $productQueries[2]);
    }
}
