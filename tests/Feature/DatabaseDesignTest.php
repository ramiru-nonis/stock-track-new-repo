<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Guards the schema design: relationships, integrity rules and the indexes that the
 * app's real queries depend on.
 */
class DatabaseDesignTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::create(['name' => 'General']);
    }

    private function makeProduct(string $sku = 'SKU-1'): Product
    {
        return Product::create([
            'category_id' => $this->category->id,
            'name' => "Product {$sku}",
            'sku' => $sku,
            'selling_price' => 10,
            'quantity' => 5,
            'low_stock_threshold' => 2,
        ]);
    }

    private function makeMovement(Product $product, ?string $createdAt = null): StockMovement
    {
        $movement = StockMovement::create([
            'product_id' => $product->id,
            'type' => 'in',
            'reason' => 'restock',
            'quantity' => 1,
        ]);

        if ($createdAt) {
            $movement->forceFill(['created_at' => $createdAt])->save();
        }

        return $movement;
    }

    // --- One-to-One: Product <-> ProductImage -----------------------------------------

    public function test_a_product_has_at_most_one_image_row(): void
    {
        $product = $this->makeProduct();
        $product->storeImage('QUJD', 'image/png', null, null);
        $product->storeImage('REVG', 'image/jpeg', null, null); // replaces, does not add

        $this->assertSame(1, ProductImage::where('product_id', $product->id)->count());
        $this->assertSame('image/jpeg', $product->image->mime);

        $this->expectException(QueryException::class); // the unique key enforces 1:1 in the DB itself
        DB::table('product_images')->insert(['product_id' => $product->id]);
    }

    public function test_listing_products_never_loads_the_image_blob(): void
    {
        $this->makeProduct('A')->storeImage(base64_encode(str_repeat('x', 1000)), 'image/png', null, null);
        $this->makeProduct('B')->storeImage(null, null, 'https://cdn.test/b.jpg', 'products/b');

        $products = Product::with('category')->get();

        foreach ($products as $product) {
            $this->assertArrayNotHasKey('data', $product->image->getAttributes());
        }
    }

    public function test_image_url_prefers_cdn_then_local_copy_then_null_without_extra_queries(): void
    {
        $cdn = $this->makeProduct('CDN');
        $cdn->storeImage('QUJD', 'image/png', 'https://cdn.test/a.jpg', 'products/a');
        $local = $this->makeProduct('LOCAL');
        $local->storeImage('QUJD', 'image/png', null, null);
        $this->makeProduct('NONE');

        DB::enableQueryLog();
        $urls = Product::all()->pluck('image_url', 'sku');
        $queries = count(DB::getQueryLog());

        $this->assertSame('https://cdn.test/a.jpg', $urls['CDN']);
        $this->assertSame(route('products.image', $local->id), $urls['LOCAL']);
        $this->assertNull($urls['NONE']);
        $this->assertSame(2, $queries, 'products + one eager-loaded images query, regardless of product count');
    }

    public function test_image_is_served_from_its_own_table_and_404s_when_absent(): void
    {
        $this->actingAs(User::factory()->create());
        $with = $this->makeProduct('WITH');
        $with->storeImage(base64_encode('PNGDATA'), 'image/png', null, null);
        $without = $this->makeProduct('WITHOUT');

        $this->get(route('products.image', $with))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertContent('PNGDATA');

        $this->get(route('products.image', $without))->assertNotFound();
    }

    public function test_remove_image_deletes_the_row(): void
    {
        $product = $this->makeProduct();
        $product->storeImage('QUJD', 'image/png', null, null);

        $product->removeImage();

        $this->assertNull($product->image);
        $this->assertNull($product->image_url);
        $this->assertSame(0, ProductImage::count());
    }

    public function test_image_is_removed_with_its_product_when_hard_deleted(): void
    {
        $product = $this->makeProduct();
        $product->storeImage('QUJD', 'image/png', null, null);

        $product->forceDelete();

        $this->assertSame(0, ProductImage::count());
    }

    // --- One-to-Many integrity ---------------------------------------------------------

    public function test_stock_ledger_cannot_be_erased_by_hard_deleting_a_product(): void
    {
        $product = $this->makeProduct();
        $this->makeMovement($product);

        try {
            $product->forceDelete();
            $this->fail('Hard-deleting a product that has stock history must be refused.');
        } catch (QueryException) {
            $this->assertSame(1, StockMovement::where('product_id', $product->id)->count());
        }
    }

    public function test_soft_deleting_a_product_keeps_its_history_readable(): void
    {
        $product = $this->makeProduct();
        $movement = $this->makeMovement($product);

        $product->delete();

        $this->assertSame($product->id, $movement->fresh()->product->id);
    }

    public function test_category_with_products_cannot_be_deleted(): void
    {
        $this->makeProduct();

        $this->expectException(QueryException::class);
        $this->category->delete();
    }

    public function test_deleting_a_user_keeps_their_movements(): void
    {
        $user = User::factory()->create();
        $movement = $this->makeMovement($this->makeProduct());
        $movement->update(['user_id' => $user->id]);

        $user->forceDelete();

        $this->assertNull($movement->fresh()->user_id);
    }

    // --- Indexes the queries rely on ---------------------------------------------------

    public function test_indexes_for_the_hot_queries_exist(): void
    {
        $expected = [
            'products' => [['created_at'], ['category_id', 'created_at'], ['name'], ['sku']],
            'stock_movements' => [
                ['created_at'], ['product_id', 'created_at'], ['user_id', 'created_at'],
                ['type', 'created_at'], ['reason', 'created_at'],
            ],
            'users' => [['role', 'is_active'], ['email']],
            'product_images' => [['product_id']],
        ];

        foreach ($expected as $table => $indexes) {
            foreach ($indexes as $columns) {
                $this->assertTrue(
                    Schema::hasIndex($table, $columns),
                    "Missing index on {$table}(" . implode(', ', $columns) . ')'
                );
            }
        }
    }

    public function test_redundant_single_column_category_index_is_gone(): void
    {
        $this->assertFalse(Schema::hasIndex('products', ['category_id']));
    }

    // --- Query behaviour ---------------------------------------------------------------

    public function test_date_range_is_inclusive_of_both_whole_days(): void
    {
        $product = $this->makeProduct();
        $before = $this->makeMovement($product, '2026-03-09 23:59:59');
        $first = $this->makeMovement($product, '2026-03-10 00:00:00');
        $last = $this->makeMovement($product, '2026-03-12 23:59:59');
        $after = $this->makeMovement($product, '2026-03-13 00:00:00');

        $ids = StockMovement::dateRange('2026-03-10', '2026-03-12')->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$first->id, $last->id], $ids);
        $this->assertNotContains($before->id, $ids);
        $this->assertNotContains($after->id, $ids);
    }

    public function test_date_range_ignores_unparseable_dates_instead_of_erroring(): void
    {
        $this->makeMovement($this->makeProduct());

        $this->assertSame(1, StockMovement::dateRange('not-a-date', '???')->count());
    }

    public function test_newest_first_is_deterministic_when_timestamps_tie(): void
    {
        $product = $this->makeProduct();
        $a = $this->makeMovement($product, '2026-03-10 10:00:00');
        $b = $this->makeMovement($product, '2026-03-10 10:00:00');
        $c = $this->makeMovement($product, '2026-03-10 10:00:00');

        $this->assertSame([$c->id, $b->id, $a->id], StockMovement::newestFirst()->pluck('id')->all());
    }
}
