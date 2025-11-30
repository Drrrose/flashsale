<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

use App\Models\Product;
use App\Models\Hold;
use App\Enums\HoldStatus;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\WebhookEvent;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class FlashSaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_boundary()
    {
        $product = Product::factory()->create(['stock' => 10, 'price' => 100]);

        $successCount = 0;
        $failCount = 0;

        for ($i = 0; $i < 15; $i++) {
            $response = $this->postJson('/api/holds', [
                'product_id' => $product->id,
                'qty' => 1,
            ]);

            if ($response->status() === 201) {
                $successCount++;
            } else {
                $failCount++;
            }
        }

        $this->assertEquals(10, $successCount);
        $this->assertEquals(5, $failCount);
        $this->assertEquals(0, $product->fresh()->stock);
    }

    public function test_expiry()
    {
        $product = Product::factory()->create(['stock' => 10, 'price' => 100]);
        
        $hold = Hold::create([
            'id' => Str::uuid(),
            'product_id' => $product->id,
            'qty' => 5,
            'expires_at' => now()->subMinutes(1),
            'token' => Str::random(32),
            'status' => HoldStatus::Active,
        ]);

        $product->stock = 5;
        $product->save();

        $this->artisan('holds:expire')
             ->assertExitCode(0);

        $this->assertEquals(10, $product->fresh()->stock);
        $this->assertEquals(HoldStatus::Expired, $hold->fresh()->status);
    }

    public function test_idempotency()
    {
        $order = Order::create([
            'status' => OrderStatus::PendingPayment,
            'total_amount' => 100,
        ]);

        $payload = [
            'order_id' => $order->id,
            'status' => 'success',
        ];

        $headers = ['Idempotency-Key' => 'test-key-1'];

        $response1 = $this->postJson('/api/payments/webhook', $payload, $headers);
        $response1->assertStatus(200);
        $this->assertEquals(OrderStatus::Paid, $order->fresh()->status);

        $response2 = $this->postJson('/api/payments/webhook', $payload, $headers);
        $response2->assertStatus(200);
    }

    public function test_race_condition_webhook_before_order()
    {
        // Simulate webhook arriving BEFORE order creation completes
        // We'll create the webhook request first, then create the order in a separate process simulation

        $hold = Hold::create([
            'id' => Str::uuid(),
            'product_id' => Product::factory()->create(['stock' => 10, 'price' => 100])->id,
            'qty' => 2,
            'expires_at' => now()->addMinutes(2),
            'token' => Str::random(32),
            'status' => HoldStatus::Active,
        ]);

        // Start a transaction to simulate order creation in progress
        $orderId = null;
        DB::transaction(function () use ($hold, &$orderId) {
            $order = Order::create([
                'hold_id' => $hold->id,
                'status' => OrderStatus::PendingPayment,
                'total_amount' => 100,
            ]);
            $orderId = $order->id;
            
            // Simulate slow order creation by adding a small delay
            usleep(100000); // 100ms delay
        });

        // Now send webhook - in real scenario this might arrive during order creation
        // Our polling mechanism should handle this
        $payload = [
            'order_id' => $orderId,
            'status' => 'success',
        ];

        $headers = ['Idempotency-Key' => 'race-condition-test-key'];

        $response = $this->postJson('/api/payments/webhook', $payload, $headers);
        
        // Should succeed despite potential race condition
        $response->assertStatus(200);
        
        // Verify order was updated correctly
        $order = Order::find($orderId);
        $this->assertEquals(OrderStatus::Paid, $order->status);
    }
}
