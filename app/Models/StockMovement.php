<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class StockMovement extends Model
{
    use HasFactory;

    public const TYPE_IN = 'in';
    public const TYPE_OUT = 'out';

    protected $fillable = [
        'product_id',
        'user_id',
        'type',
        'reason',
        'quantity',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    // --- Relationships ----------------------------------------------------------------

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** Has-One-Through: the category of the moved product (Movement -> Product -> Category). */
    public function category(): HasOneThrough
    {
        return $this->hasOneThrough(
            Category::class,
            Product::class,
            'id',           // products.id       = stock_movements.product_id
            'id',           // categories.id     = products.category_id
            'product_id',
            'category_id',
        )->withTrashedParents();
    }

    // --- Accessors & mutators -----------------------------------------------------------

    /** Reasons are stored as lower-case slugs ("Damage " -> "damage") so filters match reliably. */
    protected function reason(): Attribute
    {
        return Attribute::set(fn (string $value) => Str::lower(trim($value)));
    }

    protected function note(): Attribute
    {
        return Attribute::set(fn (?string $value) => filled($value) ? trim($value) : null);
    }

    /** +5 for receipts, -5 for issues: handy for running totals. */
    protected function signedQuantity(): Attribute
    {
        return Attribute::get(fn () => $this->type === self::TYPE_OUT ? -$this->quantity : $this->quantity);
    }

    /** "Stock In" / "Stock Out" */
    protected function typeLabel(): Attribute
    {
        return Attribute::get(fn () => $this->type === self::TYPE_OUT ? 'Stock Out' : 'Stock In');
    }

    /** "initial_seed" -> "Initial seed" */
    protected function reasonLabel(): Attribute
    {
        return Attribute::get(fn () => Str::of($this->reason)->replace('_', ' ')->ucfirst()->toString());
    }

    // --- Scopes -------------------------------------------------------------------------

    public function scopeOfType(Builder $query, ?string $type): Builder
    {
        return blank($type) ? $query : $query->where('type', $type);
    }

    public function scopeIncoming(Builder $query): Builder
    {
        return $query->where('type', self::TYPE_IN);
    }

    public function scopeOutgoing(Builder $query): Builder
    {
        return $query->where('type', self::TYPE_OUT);
    }

    public function scopeOfReason(Builder $query, ?string $reason): Builder
    {
        return blank($reason) ? $query : $query->where('reason', $reason);
    }

    public function scopeForProduct(Builder $query, mixed $productId): Builder
    {
        return blank($productId) ? $query : $query->where('product_id', $productId);
    }

    public function scopeForUser(Builder $query, mixed $userId): Builder
    {
        return blank($userId) ? $query : $query->where('user_id', $userId);
    }

    /** Movements of any product in a category (goes through the products table). */
    public function scopeForCategory(Builder $query, mixed $categoryId): Builder
    {
        return blank($categoryId)
            ? $query
            : $query->whereHas('product', fn (Builder $q) => $q->where('category_id', $categoryId));
    }

    /** Movements in the last N days (served by the created_at index). */
    public function scopeRecent(Builder $query, int $days = 7): Builder
    {
        return $query->where('created_at', '>=', now()->subDays($days));
    }

    /**
     * Inclusive date range. Compares the raw column against day boundaries instead of
     * wrapping it in DATE(), which would stop MySQL from using the created_at indexes.
     */
    public function scopeDateRange(Builder $query, ?string $fromDate, ?string $toDate): Builder
    {
        if ($from = static::parseDay($fromDate)) {
            $query->where('created_at', '>=', $from->startOfDay());
        }
        if ($to = static::parseDay($toDate)) {
            $query->where('created_at', '<=', $to->endOfDay());
        }
        return $query;
    }

    /** Newest first; `id` breaks ties so pagination is stable (served by the created_at index). */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->latest()->latest('id');
    }

    /**
     * One entry point for the history filters shared by the web UI and the API.
     * Blank / missing keys are ignored.
     *
     * @param array{product_id?: mixed, user_id?: mixed, category_id?: mixed, type?: ?string,
     *              reason?: ?string, from?: ?string, to?: ?string} $filters
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->forProduct($filters['product_id'] ?? null)
            ->forUser($filters['user_id'] ?? null)
            ->forCategory($filters['category_id'] ?? null)
            ->ofType($filters['type'] ?? null)
            ->ofReason($filters['reason'] ?? null)
            ->dateRange($filters['from'] ?? null, $filters['to'] ?? null);
    }

    /** Filters come from the URL, so an unparseable date means "no filter", not an error page. */
    private static function parseDay(?string $date): ?Carbon
    {
        if (blank($date)) {
            return null;
        }

        try {
            return Carbon::parse($date);
        } catch (\Throwable) {
            return null;
        }
    }
}
