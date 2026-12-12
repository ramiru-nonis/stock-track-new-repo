<?php

namespace App\Listeners;

use App\Events\StockMovementRecorded;
use App\Models\User;
use App\Notifications\LowStockNotification;
use App\Notifications\OutOfStockNotification;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * E-mails the owner(s) when a stock-out pushes a product to zero, or down to
 * its minimum stock level. Fires only on the moment of crossing, so a product
 * that is already low does not generate an e-mail for every further sale.
 */
class NotifyOwnersOfStockLevel implements ShouldHandleEventsAfterCommit
{
    public function handle(StockMovementRecorded $event): void
    {
        if ($event->movement->type !== 'out') {
            return;
        }

        $product = $event->product;
        $after = $product->quantity;
        $before = $after + $event->movement->quantity;
        $threshold = $product->low_stock_threshold;

        if ($after === 0 && $before > 0) {
            $notification = new OutOfStockNotification($product);
        } elseif ($after > 0 && $after <= $threshold && $before > $threshold) {
            $notification = new LowStockNotification($product);
        } else {
            return;
        }

        foreach (User::where('role', 'owner')->where('is_active', true)->get() as $owner) {
            try {
                $owner->notify($notification);
            } catch (Throwable $e) {
                // A mail failure must never break the stock movement that triggered it.
                Log::error('Stock alert e-mail failed.', [
                    'product_id' => $product->id,
                    'owner_id' => $owner->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
