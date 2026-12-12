<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Many-to-Many: a product can be bought from several suppliers and a supplier sells
 * several products. The details of each pairing (their price, their SKU, lead time,
 * which one we prefer) belong to the link itself, so they live on the pivot table.
 *
 * Safe to re-run: each table is only created if it does not exist yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers')) {
            Schema::create('suppliers', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->string('contact_name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone', 50)->nullable();
                $table->boolean('is_active')->default(true);
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('product_supplier')) {
            Schema::create('product_supplier', function (Blueprint $table) {
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->decimal('cost_price', 12, 2)->default(0.00);
                $table->string('supplier_sku', 100)->nullable();
                $table->unsignedSmallInteger('lead_time_days')->nullable();
                $table->boolean('is_preferred')->default(false);
                $table->timestamps();

                // A pair can only be linked once; this also serves "suppliers of product X".
                $table->primary(['product_id', 'supplier_id']);
                // serves "products of supplier X" (the primary key only leads with product_id).
                $table->index('supplier_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_supplier');
        Schema::dropIfExists('suppliers');
    }
};
