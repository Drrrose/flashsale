<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\WebhookEvent;
use App\Models\Order;
use App\Enums\OrderStatus;
use App\Models\Hold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class PaymentWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $idempotencyKey = $request->header('Idempotency-Key');

        if (!$idempotencyKey) {
            return response()->json(['message' => 'Idempotency-Key header missing'], 400);
        }

        $existingEvent = WebhookEvent::where('idempotency_key', $idempotencyKey)->first();

        if ($existingEvent) {
            if ($existingEvent->response_code) {
                 return response()->json(json_decode($existingEvent->response_body), $existingEvent->response_code);
            }
            return response()->json(['message' => 'Processing'], 202);
        }

        $event = WebhookEvent::create([
            'idempotency_key' => $idempotencyKey,
            'payload' => $request->all(),
        ]);

        try {
            $payload = $request->all();
            $orderId = $payload['order_id'] ?? null;
            $paymentStatus = $payload['status'] ?? 'failed';

            if (!$orderId) {
                throw new \Exception('Order ID missing in payload');
            }

            // Handle race condition: webhook might arrive before order is fully created
            // Poll for order with exponential backoff
            $order = $this->waitForOrder($orderId);

            if (!$order) {
                // Order doesn't exist after retries - this is likely an invalid webhook
                \Illuminate\Support\Facades\Log::warning("Webhook received for non-existent order: {$orderId}");
                $event->delete(); // Don't store invalid webhooks
                return response()->json(['message' => 'Order not found after retries'], 404);
            }

            DB::transaction(function () use ($order, $paymentStatus) {
                // Re-fetch with lock inside transaction
                $order = Order::lockForUpdate()->find($order->id);

                if (!$order) {
                    return; // Order was deleted between polling and transaction
                }

                if ($order->status === OrderStatus::Paid || $order->status === OrderStatus::Cancelled) {
                    return; // Already processed, skip
                }

                if ($paymentStatus === 'success') {
                    $order->status = OrderStatus::Paid;
                    $order->save();
                } else {
                    $order->status = OrderStatus::Cancelled;
                    $order->save();

                    if ($order->hold_id) {
                         $hold = Hold::find($order->hold_id);
                         if ($hold) {
                             DB::update("UPDATE products SET stock = stock + ? WHERE id = ?", [$hold->qty, $hold->product_id]);
                             Cache::forget("product_stock_{$hold->product_id}");
                         }
                    }
                }
            });

            $responseBody = ['message' => 'Processed'];
            $responseCode = 200;

            $event->update([
                'processed_at' => now(),
                'response_code' => $responseCode,
                'response_body' => json_encode($responseBody),
            ]);

            \Illuminate\Support\Facades\Log::info("Webhook processed for order {$orderId}");

            return response()->json($responseBody, $responseCode);

        } catch (\Exception $e) {
            $event->delete();
            \Illuminate\Support\Facades\Log::error("Webhook failed: " . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * Wait for order to exist with exponential backoff polling
     * Handles race condition where webhook arrives before order creation completes
     * 
     * @param int $orderId
     * @param int $maxAttempts Maximum number of retry attempts
     * @return Order|null
     */
    private function waitForOrder(int $orderId, int $maxAttempts = 5): ?Order
    {
        $attempt = 0;
        $delays = [50, 100, 200, 400, 800]; // milliseconds - total max wait = 1.55 seconds

        while ($attempt < $maxAttempts) {
            $order = Order::find($orderId);
            
            if ($order) {
                if ($attempt > 0) {
                    \Illuminate\Support\Facades\Log::info("Order {$orderId} found after {$attempt} retries (race condition handled)");
                }
                return $order;
            }

            if ($attempt < $maxAttempts - 1) {
                // Sleep for increasing amounts of time
                usleep($delays[$attempt] * 1000); // usleep takes microseconds
            }

            $attempt++;
        }

        return null; // Order not found after all retries
    }
}
