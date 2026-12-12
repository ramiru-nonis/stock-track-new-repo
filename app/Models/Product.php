<?php

namespace App\Models;

use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class Product extends Model
{
    use HasFactory;
    use SoftDeletes;

    /** Columns of the product_supplier pivot that describe a Product <-> Supplier pairing. */
    public const PIVOT_COLUMNS = ['cost_price', 'supplier_sku', 'lead_time_days', 'is_preferred'];

    public const STATUS_OUT_OF_STOCK = 'out_of_stock';
    public const STATUS_LOW_STOCK = 'low_stock';
    public const STATUS_IN_STOCK = 'in_stock';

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

    // --- Relationships ----------------------------------------------------------------

    /** Many-to-One: every product belongs to one category. */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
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

    /** One-to-Many: the full stock ledger of this product. */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** One-to-Many, pre-filtered: only the receipts (type = in). */
    public function incomingMovements(): HasMany
    {
        return $this->stockMovements()->where('type', 'in');
    }

    /** One-to-Many, pre-filtered: only the issues (type = out). */
    public function outgoingMovements(): HasMany
    {
        return $this->stockMovements()->where('type', 'out');
    }

    /** "Has one of many": just the most recent movement, eager-loadable without N+1. */
    public function latestMovement(): HasOne
    {
        return $this->hasOne(StockMovement::class)->latestOfMany();
    }

    /** Many-to-Many: who can supply this product, with each supplier's price / SKU / lead time. */
    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class)
            ->using(ProductSupplier::class)
            ->withPivot(self::PIVOT_COLUMNS)
            ->withTimestamps();
    }

    // --- Accessors & mutators -----------------------------------------------------------

    /** Names are stored trimmed, whatever the form or API client sent. */
    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value) => trim($value));
    }

    /** SKUs are always stored upper-case and trimmed, so callers cannot forget to normalise. */
    protected function sku(): Attribute
    {
        return Attribute::set(fn (string $value) => strtoupper(trim($value)));
    }

    /** An empty description is stored as NULL rather than ''. */
    protected function description(): Attribute
    {
        return Attribute::set(fn (?string $value) => filled($value) ? trim($value) : null);
    }

    /** "LKR 8,500.00" — the single place price display is formatted. */
    protected function formattedPrice(): Attribute
    {
        return Attribute::get(fn () => sprintf(
            '%s %s',
            config('services.exchangerate.base_currency', 'LKR'),
            number_format((float) $this->selling_price, 2)
        ));
    }

    /** What the units on the shelf are worth at selling price. */
    protected function inventoryValue(): Attribute
    {
        return Attribute::get(fn () => round((float) $this->selling_price * $this->quantity, 2));
    }

    /** One of the STATUS_* constants. */
    protected function stockStatus(): Attribute
    {
        return Attribute::get(function () {
            if ($this->quantity <= 0) {
                return self::STATUS_OUT_OF_STOCK;
            }

            return $this->isLowStock() ? self::STATUS_LOW_STOCK : self::STATUS_IN_STOCK;
        });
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

    // --- Scopes -------------------------------------------------------------------------

    /** Newest first; `id` breaks ties so pagination is stable (served by the created_at indexes). */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->latest()->latest('id');
    }

    public function scopeAlphabetical(Builder $query): Builder
    {
        return $query->orderBy('name');
    }

    /** At or below the product's own threshold (this includes out-of-stock products). */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('quantity', '<=', 'low_stock_threshold');
    }

    public function scopeOutOfStock(Builder $query): Builder
    {
        return $query->where('quantity', 0);
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->where('quantity', '>', 0);
    }

    public function scopeInCategory(Builder $query, mixed $categoryId): Builder
    {
        // `?category_id[]=1` arrives as an array; only a scalar id is meaningful here.
        return blank($categoryId) || !is_scalar($categoryId) ? $query : $query->where('category_id', $categoryId);
    }

    public function scopePriceBetween(Builder $query, ?float $min, ?float $max): Builder
    {
        return $query
            ->when($min !== null, fn (Builder $q) => $q->where('selling_price', '>=', $min))
            ->when($max !== null, fn (Builder $q) => $q->where('selling_price', '<=', $max));
    }

    /** Products a given supplier can deliver (Many-to-Many filter). */
    public function scopeSuppliedBy(Builder $query, Supplier|int $supplier): Builder
    {
        $id = $supplier instanceof Supplier ? $supplier->id : $supplier;

        return $query->whereHas('suppliers', fn (Builder $q) => $q->whereKey($id));
    }

    public function scopeSearch(Builder $query, mixed $term): Builder
    {
        if (Search::clean($term) === '') {
            return $query;
        }

        // Bound + wildcard-escaped LIKE; see App\Support\Search.
        return $query->where(function (Builder $sub) use ($term) {
            Search::whereLike($sub, 'name', $term);
            Search::orWhereLike($sub, 'sku', $term);
            $sub->orWhereHas('category', fn (Builder $cat) => Search::whereLike($cat, 'name', $term));
        });
    }

    /** Adds `total_in` and `total_out` (units received / issued, all time) in the same query. */
    public function scopeWithMovementTotals(Builder $query): Builder
    {
        return $query
            ->withSum(['stockMovements as total_in' => fn (Builder $q) => $q->where('type', 'in')], 'quantity')
            ->withSum(['stockMovements as total_out' => fn (Builder $q) => $q->where('type', 'out')], 'quantity');
    }

    /**
     * One entry point for the list filters shared by the web UI and the API, so both
     * interpret `search` / `category_id` identically. Blank values are ignored.
     *
     * @param array{search?: ?string, category_id?: mixed} $filters
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->search($filters['search'] ?? null)
            ->inCategory($filters['category_id'] ?? null);
    }

    // --- Behaviour ----------------------------------------------------------------------

    public function isLowStock(): bool
    {
        return $this->quantity <= $this->low_stock_threshold;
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

    /** Link (or update the link to) a supplier. Optionally make it the preferred one. */
    public function attachSupplier(
        Supplier|int $supplier,
        float $costPrice,
        ?string $supplierSku = null,
        ?int $leadTimeDays = null,
        bool $preferred = false,
    ): void {
        $id = $supplier instanceof Supplier ? $supplier->id : $supplier;

        DB::transaction(function () use ($id, $costPrice, $supplierSku, $leadTimeDays, $preferred) {
            $this->suppliers()->syncWithoutDetaching([
                $id => [
                    'cost_price' => $costPrice,
                    'supplier_sku' => $supplierSku,
                    'lead_time_days' => $leadTimeDays,
                ],
            ]);

            if ($preferred) {
                $this->setPreferredSupplier($id);
            }
        });

        $this->unsetRelation('suppliers');
    }

    /** Exactly one supplier per product can be preferred; this moves the flag atomically. */
    public function setPreferredSupplier(Supplier|int $supplier): void
    {
        $id = $supplier instanceof Supplier ? $supplier->id : $supplier;

        if (! $this->suppliers()->whereKey($id)->exists()) {
            throw new InvalidArgumentException('Link the supplier to this product before making it the preferred one.');
        }

        DB::transaction(function () use ($id) {
            $this->suppliers()->newPivotStatement()
                ->where('product_id', $this->id)
                ->update(['is_preferred' => false]);

            $this->suppliers()->updateExistingPivot($id, ['is_preferred' => true]);
        });

        $this->unsetRelation('suppliers');
    }

    public function preferredSupplier(): ?Supplier
    {
        return $this->suppliers()->wherePivot('is_preferred', true)->first();
    }
}
