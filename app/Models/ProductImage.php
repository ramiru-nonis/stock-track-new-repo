<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The picture of a product (One-to-One with Product).
 *
 * Invariant: `mime` is non-null exactly when `data` (the base64 copy) is stored, so
 * "is there a local copy?" can be answered without loading the blob.
 */
class ProductImage extends Model
{
    protected $fillable = [
        'product_id',
        'mime',
        'data',
        'cloudinary_url',
        'cloudinary_public_id',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function hasLocalCopy(): bool
    {
        return $this->mime !== null;
    }
}
