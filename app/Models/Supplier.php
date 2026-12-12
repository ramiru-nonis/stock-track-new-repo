<?php

namespace App\Models;

use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'name',
        'contact_name',
        'email',
        'phone',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    // --- Relationships ----------------------------------------------------------------

    /** Many-to-Many: the products this supplier can deliver, with the pairing's details. */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class)
            ->using(ProductSupplier::class)
            ->withPivot(Product::PIVOT_COLUMNS)
            ->withTimestamps();
    }

    // --- Accessors & mutators -----------------------------------------------------------

    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value) => trim($value));
    }

    /** Stored lower-case so lookups and uniqueness do not depend on how someone typed it. */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $value) => filled($value) ? strtolower(trim($value)) : null);
    }

    protected function phone(): Attribute
    {
        return Attribute::set(fn (?string $value) => filled($value) ? trim($value) : null);
    }

    // --- Scopes -------------------------------------------------------------------------

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeAlphabetical(Builder $query): Builder
    {
        return $query->orderBy('name');
    }

    public function scopeSearch(Builder $query, mixed $term): Builder
    {
        if (Search::clean($term) === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term) {
            Search::whereLike($q, 'name', $term);
            Search::orWhereLike($q, 'contact_name', $term);
            Search::orWhereLike($q, 'email', $term);
        });
    }
}
