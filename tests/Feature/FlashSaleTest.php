<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

use App\Models\Product;
use App\Models\Hold;
use App\Models\Order;
use App\Models\WebhookEvent;
use Illuminate\Support\Str;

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
            'status' => 'active',
        ]);

        $product->stock = 5;
        $product->save();

        $this->artisan('holds:expire')
             ->assertExitCode(0);

        $this->assertEquals(10, $product->fresh()->stock);
        $this->assertEquals('expired', $hold->fresh()->status);
    }

    public function test_idempotency()
    {
        $order = Order::create([
            'status' => 'pending_payment',
            'total_amount' => 100,
        ]);

        $payload = [
            'order_id' => $order->id,
            'status' => 'success',
        ];

        $headers = ['Idempotency-Key' => 'test-key-1'];

        $response1 = $this->postJson('/api/payments/webhook', $payload, $headers);
        $response1->assertStatus(200);
        $this->assertEquals('paid', $order->fresh()->status);

        $response2 = $this->postJson('/api/payments/webhook', $payload, $headers);
        $response2->assertStatus(200);
    }
}
