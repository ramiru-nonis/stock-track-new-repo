<?php

namespace App\Notifications;

use App\Models\Product;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LowStockNotification extends Notification
{
    public function __construct(public Product $product) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $p = $this->product;
        $remaining = $p->quantity === 1 ? 'unit of' : 'units of';
        $verb = $p->quantity === 1 ? 'remains' : 'remain';

        return (new MailMessage)
            ->subject("Low stock: {$p->name}")
            ->greeting("Hello {$notifiable->name},")
            ->line("Only {$p->quantity} {$remaining} **{$p->name}** {$verb} in stock.")
            ->line("SKU: {$p->sku} · Minimum stock level: {$p->low_stock_threshold}")
            ->action('View low stock items', route('low-stock'))
            ->line('Consider restocking soon to avoid running out.');
    }
}
