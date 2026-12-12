<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Splits the product image out of `products` into its own One-to-One table.
 *
 * Why: `image_data` holds the whole picture as base64 (up to ~2.7 MB each). While it
 * lived on `products`, every product list, search, dropdown and API page read those
 * blobs from disk even though only a thumbnail URL was needed. Moving it out keeps
 * `products` narrow and lets the image be loaded only when it is actually served.
 *
 * Safe to re-run: every step checks the current state first, and existing images are
 * copied (never moved) before the old columns are dropped.
 */
return new class extends Migration
{
    private const LEGACY_COLUMNS = ['image_data', 'image_mime', 'cloudinary_url', 'cloudinary_public_id'];

    public function up(): void
    {
        if (! Schema::hasTable('product_images')) {
            Schema::create('product_images', function (Blueprint $table) {
                $table->id();
                // unique() is what makes this One-to-One rather than One-to-Many.
                $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
                // Invariant: `mime` is non-null exactly when `data` is stored. Lists check
                // `mime` to know a local copy exists without ever reading the blob.
                $table->string('mime')->nullable();
                $table->longText('data')->nullable();          // base64 copy stored in the DB
                $table->text('cloudinary_url')->nullable();    // CDN copy
                $table->string('cloudinary_public_id')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasColumn('products', 'image_data')) {
            // Server-side INSERT ... SELECT: the blobs never pass through PHP memory.
            DB::table('product_images')->insertUsing(
                ['product_id', 'mime', 'data', 'cloudinary_url', 'cloudinary_public_id', 'created_at', 'updated_at'],
                DB::table('products')
                    ->select('id')
                    // keep the mime <=> data invariant (the old code defaulted a missing mime to jpeg)
                    ->selectRaw("CASE WHEN image_data IS NOT NULL AND image_data != '' THEN COALESCE(image_mime, 'image/jpeg') END")
                    ->selectRaw("NULLIF(image_data, '')")
                    ->selectRaw("NULLIF(cloudinary_url, '')")
                    ->selectRaw("NULLIF(cloudinary_public_id, '')")
                    ->selectRaw('CURRENT_TIMESTAMP, CURRENT_TIMESTAMP')
                    ->where(function ($q) {
                        $q->where('image_data', '!=', '')
                            ->orWhere('cloudinary_url', '!=', '')
                            ->orWhere('cloudinary_public_id', '!=', '');
                    })
                    ->whereNotIn('id', DB::table('product_images')->select('product_id'))
            );
        }

        $present = array_values(array_filter(
            self::LEGACY_COLUMNS,
            fn (string $column) => Schema::hasColumn('products', $column)
        ));

        if ($present !== []) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn($present));
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'image_data')) {
                $table->longText('image_data')->nullable()->after('description');
            }
            if (! Schema::hasColumn('products', 'image_mime')) {
                $table->string('image_mime')->nullable()->after('image_data');
            }
            if (! Schema::hasColumn('products', 'cloudinary_url')) {
                $table->text('cloudinary_url')->nullable()->after('image_mime');
            }
            if (! Schema::hasColumn('products', 'cloudinary_public_id')) {
                $table->string('cloudinary_public_id')->nullable()->after('cloudinary_url');
            }
        });

        if (Schema::hasTable('product_images')) {
            // Row by row (in chunks) so a rollback never loads every blob into memory at once.
            DB::table('product_images')->orderBy('id')->chunkById(50, function ($images) {
                foreach ($images as $image) {
                    DB::table('products')->where('id', $image->product_id)->update([
                        'image_data' => $image->data,
                        'image_mime' => $image->mime,
                        'cloudinary_url' => $image->cloudinary_url,
                        'cloudinary_public_id' => $image->cloudinary_public_id,
                    ]);
                }
            });

            Schema::drop('product_images');
        }
    }
};
