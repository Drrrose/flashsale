<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Hold;
use App\Models\Product;
use App\Models\Order;
use App\Enums\HoldStatus;
use App\Enums\OrderStatus;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class FlashSaleController extends Controller
{
    public function show($id)
    {
        // Use Cache to store this value, but ensure it is invalidated/updated immediately on stock changes
        $stock = Cache::remember("product_stock_{$id}", 60, function () use ($id) {
            return Product::findOrFail($id)->stock;
        });

        return response()->json(['stock' => $stock]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'qty' => 'required|integer|min:1',
        ]);

        $productId = $request->product_id;
        $qty = $request->qty;

        try {
            return DB::transaction(function () use ($productId, $qty) {
                // Lock for update or raw update
                // Using raw update for efficiency and atomicity
                $affected = DB::update("UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?", [$qty, $productId, $qty]);

                if ($affected === 0) {
                    \Illuminate\Support\Facades\Log::info("Stock contention or sold out for product {$productId}");
                    return response()->json(['message' => 'Sold Out'], 409);
                }

                $hold = Hold::create([
                    'id' => Str::uuid(),
                    'product_id' => $productId,
                    'qty' => $qty,
                    'expires_at' => now()->addMinutes(2),
                    'token' => Str::random(32),
                    'status' => HoldStatus::Active,
                ]);

                // Invalidate cache
                Cache::forget("product_stock_{$productId}");

                return response()->json([
                    'hold_id' => $hold->id,
                    'expires_at' => $hold->expires_at,
                    'token' => $hold->token
                ], 201);
            });
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() == 1213) { // Deadlock
                \Illuminate\Support\Facades\Log::warning("Deadlock detected in FlashSaleController::store: " . $e->getMessage());
                return response()->json(['message' => 'Deadlock detected, please retry'], 409);
            }
            \Illuminate\Support\Facades\Log::error("Database error in FlashSaleController::store: " . $e->getMessage());
            return response()->json(['message' => 'Database error'], 500);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Error in FlashSaleController::store: " . $e->getMessage());
            return response()->json(['message' => 'Error processing request'], 500);
        }
    }

    public function storeOrder(Request $request)
    {
        $request->validate([
            'hold_id' => 'required|exists:holds,id',
        ]);

        $holdId = $request->hold_id;

        try {
            return DB::transaction(function () use ($holdId) {
                $hold = Hold::where('id', $holdId)->lockForUpdate()->first();

                if (!$hold) {
                    return response()->json(['message' => 'Hold not found'], 404);
                }

                if ($hold->status !== HoldStatus::Active) {
                    return response()->json(['message' => 'Hold is not active'], 400);
                }

                if ($hold->expires_at < now()) {
                    return response()->json(['message' => 'Hold expired'], 400);
                }

                $hold->status = HoldStatus::ConvertedToOrder;
                $hold->save();

                $product = Product::find($hold->product_id);
                $totalAmount = $product->price * $hold->qty;

                $order = Order::create([
                    'hold_id' => $hold->id,
                    'status' => OrderStatus::PendingPayment,
                    'total_amount' => $totalAmount,
                ]);

                return response()->json(['order_id' => $order->id, 'status' => $order->status], 201);
            });
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error processing request: ' . $e->getMessage()], 500);
        }
    }
}
