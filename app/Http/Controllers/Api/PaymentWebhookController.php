<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\WebhookEvent;
use App\Models\Order;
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

            DB::transaction(function () use ($orderId, $paymentStatus) {
                $order = Order::lockForUpdate()->find($orderId);

                if (!$order) {
                    throw new \Exception('Order not found');
                }

                if ($order->status === 'paid' || $order->status === 'cancelled') {
                    return;
                }

                if ($paymentStatus === 'success') {
                    $order->status = 'paid';
                    $order->save();
                } else {
                    $order->status = 'cancelled';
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
}
