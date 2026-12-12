<?php

namespace App\Notifications;

use App\Models\Product;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OutOfStockNotification extends Notification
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

        return (new MailMessage)
            ->subject("Out of stock: {$p->name}")
            ->greeting("Hello {$notifiable->name},")
            ->line("**{$p->name}** is now out of stock (0 units left).")
            ->line("SKU: {$p->sku}")
            ->action('Record a Stock In', route('stock.in'))
            ->line('It cannot be sold or dispatched until it is restocked.');
    }
}
