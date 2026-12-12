<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Relationships, accessors/mutators and query scopes of the Eloquent models.
 */
class EloquentFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::create(['name' => 'General']);
    }

    private function product(string $sku = 'SKU-1', array $overrides = []): Product
    {
        return Product::create($overrides + [
            'category_id' => $this->category->id,
            'name' => "Product {$sku}",
            'sku' => $sku,
            'selling_price' => 100,
            'quantity' => 10,
            'low_stock_threshold' => 3,
        ]);
    }

    private function movement(Product $product, string $type = 'in', int $qty = 1, array $extra = []): StockMovement
    {
        return StockMovement::create($extra + [
            'product_id' => $product->id,
            'type' => $type,
            'reason' => $type === 'in' ? 'restock' : 'sale',
            'quantity' => $qty,
        ]);
    }

    // =========================== Relationships =======================================

    public function test_many_to_many_product_supplier_with_pivot_details(): void
    {
        $product = $this->product();
        $a = Supplier::create(['name' => 'Alpha']);
        $b = Supplier::create(['name' => 'Beta']);

        $product->attachSupplier($a, 70.5, 'A-1', 3);
        $product->attachSupplier($b, 80, 'B-1', 9);

        $this->assertCount(2, $product->suppliers);
        $pivot = $product->suppliers->firstWhere('id', $a->id)->pivot;
        $this->assertSame('70.50', $pivot->cost_price);        // cast on the pivot model
        $this->assertSame('A-1', $pivot->supplier_sku);
        $this->assertSame(3, $pivot->lead_time_days);
        $this->assertFalse($pivot->is_preferred);

        // inverse side
        $this->assertSame([$product->id], $a->products->pluck('id')->all());
    }

    public function test_linking_the_same_pair_twice_updates_instead_of_duplicating(): void
    {
        $product = $this->product();
        $supplier = Supplier::create(['name' => 'Alpha']);

        $product->attachSupplier($supplier, 10);
        $product->attachSupplier($supplier, 12, 'NEW', 5);

        $this->assertSame(1, DB::table('product_supplier')->count());
        $this->assertSame('12.00', $product->suppliers()->first()->pivot->cost_price);
    }

    public function test_only_one_supplier_can_be_preferred_per_product(): void
    {
        $product = $this->product();
        $a = Supplier::create(['name' => 'Alpha']);
        $b = Supplier::create(['name' => 'Beta']);
        $product->attachSupplier($a, 10, preferred: true);
        $product->attachSupplier($b, 11);

        $this->assertSame($a->id, $product->preferredSupplier()->id);

        $product->setPreferredSupplier($b);

        $this->assertSame($b->id, $product->preferredSupplier()->id);
        $this->assertSame(1, DB::table('product_supplier')->where('product_id', $product->id)->where('is_preferred', true)->count());
    }

    public function test_preferred_flag_of_one_product_does_not_touch_another_products_links(): void
    {
        $supplier = Supplier::create(['name' => 'Alpha']);
        $one = $this->product('ONE');
        $two = $this->product('TWO');
        $one->attachSupplier($supplier, 1, preferred: true);
        $two->attachSupplier($supplier, 2, preferred: true);

        $this->assertSame($supplier->id, $one->preferredSupplier()->id);
        $this->assertSame($supplier->id, $two->preferredSupplier()->id);
    }

    public function test_cannot_prefer_a_supplier_that_is_not_linked(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->product()->setPreferredSupplier(Supplier::create(['name' => 'Stranger']));
    }

    public function test_supplied_by_scope_filters_through_the_pivot(): void
    {
        $supplier = Supplier::create(['name' => 'Alpha']);
        $linked = $this->product('LINKED');
        $this->product('OTHER');
        $linked->attachSupplier($supplier, 5);

        $this->assertSame(['LINKED'], Product::suppliedBy($supplier)->pluck('sku')->all());
    }

    public function test_user_handled_products_uses_the_ledger_as_pivot_without_duplicates(): void
    {
        $user = User::factory()->create();
        $p1 = $this->product('P1');
        $p2 = $this->product('P2');
        $this->product('P3');
        $this->movement($p1, extra: ['user_id' => $user->id]);
        $this->movement($p1, 'out', extra: ['user_id' => $user->id]);
        $this->movement($p2, extra: ['user_id' => $user->id]);

        $this->assertEqualsCanonicalizing(['P1', 'P2'], $user->handledProducts()->pluck('sku')->all());
    }

    public function test_has_many_through_category_to_movements(): void
    {
        $other = Category::create(['name' => 'Other']);
        $mine = $this->product('MINE');
        $theirs = $this->product('THEIRS', ['category_id' => $other->id]);
        $this->movement($mine);
        $this->movement($mine, 'out');
        $this->movement($theirs);

        $this->assertSame(2, $this->category->stockMovements()->count());
        $this->assertSame(1, $other->stockMovements()->count());
    }

    public function test_through_relations_still_work_after_the_product_is_soft_deleted(): void
    {
        $product = $this->product();
        $movement = $this->movement($product);
        $product->delete();

        $this->assertSame(1, $this->category->stockMovements()->count());
        $this->assertSame($this->category->id, $movement->fresh()->category->id);
    }

    public function test_movement_category_has_one_through(): void
    {
        $movement = $this->movement($this->product());

        $this->assertSame('General', $movement->category->name);
    }

    public function test_latest_of_many_can_be_eager_loaded(): void
    {
        $p = $this->product();
        $this->movement($p, qty: 1);
        $last = $this->movement($p, qty: 9);
        $user = User::factory()->create();
        $this->movement($p, extra: ['user_id' => $user->id]);

        $this->assertSame($last->id + 1, Product::with('latestMovement')->find($p->id)->latestMovement->id);
        $this->assertSame($last->id + 1, $user->latestMovement->id);
    }

    public function test_filtered_has_many_relations(): void
    {
        $p = $this->product();
        $this->movement($p, 'in');
        $this->movement($p, 'in');
        $this->movement($p, 'out');

        $this->assertSame(2, $p->incomingMovements()->count());
        $this->assertSame(1, $p->outgoingMovements()->count());
    }

    public function test_category_low_stock_products_relation_and_scope(): void
    {
        $this->product('FINE');
        $this->product('LOW', ['quantity' => 2]);
        $empty = Category::create(['name' => 'Empty']);

        $this->assertSame(['LOW'], $this->category->lowStockProducts->pluck('sku')->all());
        $this->assertSame([$this->category->id], Category::havingLowStock()->pluck('id')->all());
        $this->assertFalse(Category::havingLowStock()->whereKey($empty->id)->exists());
    }

    // ======================= Accessors & mutators ====================================

    public function test_product_mutators_normalise_input(): void
    {
        $p = $this->product('  ab-12 ', ['name' => '  Spaced Name  ', 'description' => '   ']);

        $this->assertSame('AB-12', $p->fresh()->sku);
        $this->assertSame('Spaced Name', $p->fresh()->name);
        $this->assertNull($p->fresh()->description);
    }

    public function test_product_accessors(): void
    {
        $p = $this->product('A', ['selling_price' => 8500, 'quantity' => 4, 'low_stock_threshold' => 5]);

        $this->assertSame('LKR 8,500.00', $p->formatted_price);
        $this->assertSame(34000.0, $p->inventory_value);
        $this->assertSame(Product::STATUS_LOW_STOCK, $p->stock_status);

        $p->quantity = 0;
        $this->assertSame(Product::STATUS_OUT_OF_STOCK, $p->stock_status);
        $p->quantity = 50;
        $this->assertSame(Product::STATUS_IN_STOCK, $p->stock_status);
    }

    public function test_computed_accessors_are_not_added_to_every_serialization(): void
    {
        $this->assertArrayNotHasKey('formatted_price', $this->product()->toArray());
    }

    public function test_user_email_and_name_are_normalised_on_save(): void
    {
        $user = User::factory()->create(['email' => '  Ann.Lee@Shop.COM ', 'name' => '  Ann Lee ']);

        $this->assertSame('ann.lee@shop.com', $user->fresh()->email);
        $this->assertSame('Ann Lee', $user->fresh()->name);
        $this->assertSame('AL', $user->initials);
        $this->assertSame('Staff', User::factory()->create(['role' => 'staff'])->role_label);
    }

    public function test_movement_reason_is_normalised_and_labelled(): void
    {
        $m = $this->movement($this->product(), extra: ['reason' => '  Initial_Seed ', 'note' => '  ']);

        $this->assertSame('initial_seed', $m->fresh()->reason);
        $this->assertSame('Initial seed', $m->reason_label);
        $this->assertNull($m->fresh()->note);
    }

    public function test_movement_signed_quantity_and_type_label(): void
    {
        $in = $this->movement($this->product(), 'in', 5);
        $out = $this->movement($this->product('B'), 'out', 5);

        $this->assertSame(5, $in->signed_quantity);
        $this->assertSame(-5, $out->signed_quantity);
        $this->assertSame('Stock In', $in->type_label);
        $this->assertSame('Stock Out', $out->type_label);
    }

    public function test_supplier_mutators(): void
    {
        $s = Supplier::create(['name' => ' Alpha ', 'email' => ' SALES@Alpha.TEST ', 'phone' => '']);

        $this->assertSame('Alpha', $s->fresh()->name);
        $this->assertSame('sales@alpha.test', $s->fresh()->email);
        $this->assertNull($s->fresh()->phone);
    }

    // ============================== Scopes ===========================================

    public function test_product_stock_scopes(): void
    {
        $this->product('OK', ['quantity' => 50]);
        $this->product('LOW', ['quantity' => 2]);
        $this->product('ZERO', ['quantity' => 0]);

        $this->assertEqualsCanonicalizing(['LOW', 'ZERO'], Product::lowStock()->pluck('sku')->all());
        $this->assertSame(['ZERO'], Product::outOfStock()->pluck('sku')->all());
        $this->assertEqualsCanonicalizing(['OK', 'LOW'], Product::inStock()->pluck('sku')->all());
    }

    public function test_product_filter_scope_combines_search_and_category_and_ignores_blanks(): void
    {
        $other = Category::create(['name' => 'Other']);
        $this->product('APPLE');
        $this->product('APRICOT', ['category_id' => $other->id]);

        $this->assertCount(2, Product::filter([])->get());
        $this->assertCount(2, Product::filter(['search' => '', 'category_id' => ''])->get());
        $this->assertSame(['APRICOT'], Product::filter(['search' => 'AP', 'category_id' => $other->id])->pluck('sku')->all());
        $this->assertSame(['APPLE'], Product::filter(['search' => 'apple'])->pluck('sku')->all());
    }

    public function test_price_between_scope(): void
    {
        $this->product('CHEAP', ['selling_price' => 10]);
        $this->product('MID', ['selling_price' => 50]);
        $this->product('DEAR', ['selling_price' => 500]);

        $this->assertSame(['MID'], Product::priceBetween(20, 100)->pluck('sku')->all());
        $this->assertEqualsCanonicalizing(['MID', 'DEAR'], Product::priceBetween(20, null)->pluck('sku')->all());
        $this->assertCount(3, Product::priceBetween(null, null)->get());
    }

    public function test_with_movement_totals_scope_does_aggregation_in_one_query(): void
    {
        $p = $this->product();
        $this->movement($p, 'in', 10);
        $this->movement($p, 'in', 5);
        $this->movement($p, 'out', 4);

        DB::enableQueryLog();
        $row = Product::withMovementTotals()->findOrFail($p->id);
        $queries = collect(DB::getQueryLog())->pluck('query')->reject(fn ($q) => str_contains($q, 'product_images'));

        $this->assertSame(15, (int) $row->total_in);
        $this->assertSame(4, (int) $row->total_out);
        $this->assertCount(1, $queries);
    }

    public function test_movement_scopes(): void
    {
        $other = Category::create(['name' => 'Other']);
        $a = $this->product('A');
        $b = $this->product('B', ['category_id' => $other->id]);
        $in = $this->movement($a, 'in');
        $out = $this->movement($a, 'out');
        $inOther = $this->movement($b, 'in');
        $old = $this->movement($a, 'in');
        $old->forceFill(['created_at' => now()->subDays(30)])->save();

        $this->assertEqualsCanonicalizing([$in->id, $inOther->id, $old->id], StockMovement::incoming()->pluck('id')->all());
        $this->assertSame([$out->id], StockMovement::outgoing()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$in->id, $out->id, $inOther->id], StockMovement::recent(7)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$in->id, $out->id, $old->id], StockMovement::forCategory($this->category->id)->pluck('id')->all());
    }

    public function test_movement_filter_scope_combines_filters_and_ignores_blanks(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $this->movement($a, 'in');
        $target = $this->movement($a, 'out');
        $this->movement($b, 'out');

        $this->assertCount(3, StockMovement::filter([])->get());
        $this->assertCount(3, StockMovement::filter(['product_id' => '', 'type' => '', 'from' => ''])->get());
        $this->assertSame([$target->id], StockMovement::filter(['product_id' => $a->id, 'type' => 'out'])->pluck('id')->all());
    }

    public function test_user_scopes(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'is_active' => true]);
        $staff = User::factory()->create(['role' => 'staff', 'is_active' => true, 'name' => 'Zed']);
        $off = User::factory()->create(['role' => 'staff', 'is_active' => false, 'name' => 'Abe']);
        $invited = User::factory()->create(['role' => 'staff']);
        $invited->issueInvitationToken();

        $this->assertSame([$owner->id], User::owners()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$staff->id, $off->id, $invited->id], User::staff()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$owner->id, $staff->id, $invited->id], User::active()->pluck('id')->all());
        $this->assertSame([$invited->id], User::pendingInvitation()->pluck('id')->all());
        $this->assertSame([$off->id], User::staff()->search('abe')->pluck('id')->all());
        $this->assertSame('Abe', User::staff()->alphabetical()->first()->name);
    }

    public function test_supplier_and_category_scopes(): void
    {
        Supplier::create(['name' => 'Zeta', 'is_active' => true]);
        Supplier::create(['name' => 'Alpha', 'is_active' => false, 'contact_name' => 'Nimal']);
        Category::create(['name' => 'Apples']);

        $this->assertSame(['Zeta'], Supplier::active()->pluck('name')->all());
        $this->assertSame(['Alpha', 'Zeta'], Supplier::alphabetical()->pluck('name')->all());
        $this->assertSame(['Alpha'], Supplier::search('nimal')->pluck('name')->all());
        $this->assertSame(['Apples'], Category::search('appl')->pluck('name')->all());
        $this->assertSame(['Apples', 'General'], Category::alphabetical()->pluck('name')->all());
    }
}
