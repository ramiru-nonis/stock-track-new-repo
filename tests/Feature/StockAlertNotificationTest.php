<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Notifications\LowStockNotification;
use App\Notifications\OutOfStockNotification;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class StockAlertNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'owner', 'is_active' => true]);
        $this->staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
        Notification::fake();
    }

    private function product(int $qty, int $threshold = 5): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Peripherals'])->id,
            'name' => 'Wireless Keyboard',
            'sku' => 'KB-' . uniqid(),
            'selling_price' => 20,
            'quantity' => $qty,
            'low_stock_threshold' => $threshold,
        ]);
    }

    private function sell(Product $p, int $qty): void
    {
        app(StockService::class)->stockOut($p, $this->staff, $qty, 'sale');
    }

    public function test_owner_is_notified_when_stock_drops_to_minimum_level(): void
    {
        $p = $this->product(10, 5);

        $this->sell($p, 5); // 10 -> 5

        Notification::assertSentTo($this->owner, LowStockNotification::class, fn ($n) => $n->product->id === $p->id);
        Notification::assertNotSentTo($this->staff, LowStockNotification::class);
        Notification::assertNothingSentTo($this->staff);
    }

    public function test_no_alert_while_stock_is_still_above_minimum(): void
    {
        $p = $this->product(10, 5);

        $this->sell($p, 4); // 10 -> 6

        Notification::assertNothingSent();
    }

    public function test_no_repeat_low_stock_alert_for_each_further_sale(): void
    {
        $p = $this->product(10, 5);

        $this->sell($p, 6); // 10 -> 4 : crosses threshold
        $this->sell($p, 1); // 4 -> 3 : already low, no new alert

        Notification::assertSentToTimes($this->owner, LowStockNotification::class, 1);
    }

    public function test_owner_is_notified_when_stock_reaches_zero(): void
    {
        $p = $this->product(3, 5); // already low, sells out

        $this->sell($p, 3);

        Notification::assertSentTo($this->owner, OutOfStockNotification::class);
        Notification::assertNotSentTo($this->owner, LowStockNotification::class);
    }

    public function test_going_straight_from_healthy_to_zero_sends_only_out_of_stock(): void
    {
        $p = $this->product(10, 5);

        $this->sell($p, 10);

        Notification::assertSentToTimes($this->owner, OutOfStockNotification::class, 1);
        Notification::assertNotSentTo($this->owner, LowStockNotification::class);
    }

    public function test_stock_in_never_triggers_alerts(): void
    {
        $p = $this->product(1, 5);

        app(StockService::class)->stockIn($p, $this->staff, 2, 'purchase');

        Notification::assertNothingSent();
    }

    public function test_alert_message_matches_expected_wording(): void
    {
        $p = $this->product(5, 5);

        $mail = (new LowStockNotification($p))->toMail($this->owner);

        $this->assertContains('Only 5 units of **Wireless Keyboard** remain in stock.', $mail->introLines);
    }

    public function test_deactivated_owner_is_not_notified(): void
    {
        $this->owner->forceFill(['is_active' => false])->save();
        $p = $this->product(2, 5);

        $this->sell($p, 2);

        Notification::assertNothingSent();
    }
}
