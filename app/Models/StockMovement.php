<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use HasFactory;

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

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function scopeOfType(Builder $query, ?string $type): Builder
    {
        if (empty($type)) {
            return $query;
        }
        return $query->where('type', $type);
    }

    public function scopeOfReason(Builder $query, ?string $reason): Builder
    {
        if (empty($reason)) {
            return $query;
        }
        return $query->where('reason', $reason);
    }

    public function scopeForProduct(Builder $query, mixed $productId): Builder
    {
        if (empty($productId)) {
            return $query;
        }
        return $query->where('product_id', $productId);
    }

    public function scopeForUser(Builder $query, mixed $userId): Builder
    {
        if (empty($userId)) {
            return $query;
        }
        return $query->where('user_id', $userId);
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

    /** Filters come from the URL, so an unparseable date means "no filter", not an error page. */
    private static function parseDay(?string $date): ?Carbon
    {
        if (empty($date)) {
            return null;
        }

        try {
            return Carbon::parse($date);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Newest first; `id` breaks ties so pagination is stable (served by the created_at index). */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->latest()->latest('id');
    }
}
