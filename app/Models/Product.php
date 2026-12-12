<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'category_id',
        'name',
        'sku',
        'description',
        'selling_price',
        'quantity',
        'low_stock_threshold',
    ];

    /**
     * Always load the (light) image row with the product so `image_url` never triggers
     * one query per product. The base64 blob is deliberately not part of this load.
     */
    protected $with = ['image'];

    protected $hidden = ['image'];

    protected $appends = [
        'image_url',
    ];

    protected function casts(): array
    {
        return [
            'selling_price' => 'decimal:2',
            'quantity' => 'integer',
            'low_stock_threshold' => 'integer',
        ];
    }

    public function getImageUrlAttribute(): ?string
    {
        $image = $this->image;

        if (!empty($image?->cloudinary_url)) {
            return $image->cloudinary_url;
        }

        if ($image?->hasLocalCopy()) {
            return route('products.image', $this->id);
        }

        return null;
    }

    /**
     * One-to-One. Selects every column except the blob (`data`); the foreign key must be
     * included for Eloquent to match rows. Use ProductImage directly to read the blob.
     */
    public function image(): HasOne
    {
        return $this->hasOne(ProductImage::class)->select([
            'product_images.id',
            'product_images.product_id',
            'product_images.mime',
            'product_images.cloudinary_url',
            'product_images.cloudinary_public_id',
        ]);
    }

    /** Create or replace this product's image. Pass nulls for parts that do not exist. */
    public function storeImage(?string $base64Data, ?string $mime, ?string $cloudinaryUrl, ?string $cloudinaryPublicId): void
    {
        ProductImage::updateOrCreate(
            ['product_id' => $this->id],
            [
                'data' => $base64Data,
                'mime' => $base64Data !== null ? ($mime ?? 'image/jpeg') : null,
                'cloudinary_url' => $cloudinaryUrl,
                'cloudinary_public_id' => $cloudinaryPublicId,
            ]
        );

        $this->unsetRelation('image');
        $this->load('image');
    }

    public function removeImage(): void
    {
        ProductImage::where('product_id', $this->id)->delete();

        $this->setRelation('image', null);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** Newest first; `id` breaks ties so pagination is stable (served by the created_at indexes). */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->latest()->latest('id');
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('quantity', '<=', 'low_stock_threshold');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (empty($term)) {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($term) {
            $sub->where('name', 'like', '%' . $term . '%')
                ->orWhere('sku', 'like', '%' . $term . '%')
                ->orWhereHas('category', function (Builder $cat) use ($term) {
                    $cat->where('name', 'like', '%' . $term . '%');
                });
        });
    }

    public function isLowStock(): bool
    {
        return $this->quantity <= $this->low_stock_threshold;
    }
}
