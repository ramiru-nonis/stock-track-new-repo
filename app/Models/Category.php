<?php

namespace App\Models;

use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Category extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
    ];

    // --- Relationships ----------------------------------------------------------------

    /** One-to-Many. */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** One-to-Many, pre-filtered: the products of this category that need restocking. */
    public function lowStockProducts(): HasMany
    {
        return $this->products()->lowStock();
    }

    /**
     * Has-Many-Through: every stock movement of every product in this category
     * (Category -> Product -> StockMovement) without hand-written joins.
     */
    public function stockMovements(): HasManyThrough
    {
        return $this->hasManyThrough(StockMovement::class, Product::class)->withTrashedParents();
    }

    // --- Accessors & mutators -----------------------------------------------------------

    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value) => trim($value));
    }

    protected function description(): Attribute
    {
        return Attribute::set(fn (?string $value) => filled($value) ? trim($value) : null);
    }

    // --- Scopes -------------------------------------------------------------------------

    public function scopeAlphabetical(Builder $query): Builder
    {
        return $query->orderBy('name');
    }

    public function scopeSearch(Builder $query, mixed $term): Builder
    {
        return Search::clean($term) === '' ? $query : Search::whereLike($query, 'name', $term);
    }

    /** Only categories that contain at least one product that needs restocking. */
    public function scopeHavingLowStock(Builder $query): Builder
    {
        return $query->whereHas('products', fn (Builder $q) => $q->lowStock());
    }
}
