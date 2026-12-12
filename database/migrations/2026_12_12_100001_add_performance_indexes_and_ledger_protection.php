<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes chosen from the queries the app actually runs (see "serves" notes), plus one
 * integrity fix: the stock ledger must not be deletable by cascade.
 *
 * Safe to re-run: each index / constraint is only touched if it is in the expected state.
 */
return new class extends Migration
{
    public function up(): void
    {
        // products ---------------------------------------------------------------------
        // serves: product list / API `latest()` (ORDER BY created_at DESC, id DESC).
        $this->addIndex('products', ['created_at']);
        // serves: category filter + newest first. Its left-most column also covers the
        // category_id foreign key, so the old single-column index is now redundant.
        $this->addIndex('products', ['category_id', 'created_at']);
        $this->dropIndex('products', ['category_id']);

        // stock_movements --------------------------------------------------------------
        // serves: Dashboard "recent 10", the 7-day count, unfiltered history, API index.
        $this->addIndex('stock_movements', ['created_at']);
        // serves: history filtered by type / reason, newest first.
        $this->addIndex('stock_movements', ['type', 'created_at']);
        $this->addIndex('stock_movements', ['reason', 'created_at']);

        // users ------------------------------------------------------------------------
        // serves: staff list (role = staff) and owner notifications (role = owner AND is_active).
        $this->addIndex('users', ['role', 'is_active']);

        // Ledger protection --------------------------------------------------------------
        // Was ON DELETE CASCADE: force-deleting a product silently erased its whole audit
        // trail. RESTRICT makes that fail loudly instead. (Normal deletes are soft deletes,
        // so they are unaffected.)
        if ($this->productForeignKeyAction() === 'cascade') {
            Schema::table('stock_movements', fn (Blueprint $t) => $t->dropForeign(['product_id']));
            Schema::table('stock_movements', fn (Blueprint $t) => $t->foreign('product_id')
                ->references('id')->on('products')->restrictOnDelete());
        }
    }

    public function down(): void
    {
        if ($this->productForeignKeyAction() !== 'cascade') {
            Schema::table('stock_movements', fn (Blueprint $t) => $t->dropForeign(['product_id']));
            Schema::table('stock_movements', fn (Blueprint $t) => $t->foreign('product_id')
                ->references('id')->on('products')->cascadeOnDelete());
        }

        $this->addIndex('products', ['category_id']); // before dropping the composite that backs the FK
        $this->dropIndex('products', ['category_id', 'created_at']);
        $this->dropIndex('products', ['created_at']);

        $this->dropIndex('stock_movements', ['reason', 'created_at']);
        $this->dropIndex('stock_movements', ['type', 'created_at']);
        $this->dropIndex('stock_movements', ['created_at']);

        $this->dropIndex('users', ['role', 'is_active']);
    }

    private function addIndex(string $table, array $columns): void
    {
        if (! Schema::hasIndex($table, $columns)) {
            Schema::table($table, fn (Blueprint $t) => $t->index($columns));
        }
    }

    private function dropIndex(string $table, array $columns): void
    {
        if (Schema::hasIndex($table, $columns)) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex($columns));
        }
    }

    /** 'cascade', 'restrict', 'no action', ... for stock_movements.product_id, or null if none. */
    private function productForeignKeyAction(): ?string
    {
        foreach (Schema::getForeignKeys('stock_movements') as $fk) {
            if ($fk['columns'] === ['product_id']) {
                return strtolower($fk['on_delete']);
            }
        }

        return null;
    }
};
