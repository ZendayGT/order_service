<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Jobs\PublishOrderEventJob;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $orders = Order::with('items')
            ->when($request->user_id, fn($q) => $q->where('user_id', $request->user_id))
            ->when($request->status,  fn($q) => $q->where('status', $request->status))
            ->orderByDesc('created_at')
            ->paginate($request->per_page ?? 10);

        return response()->json(['data' => $orders]);
    }

    public function show(int $id): JsonResponse
    {
        $order = Order::with('items')->findOrFail($id);

        return response()->json(['data' => $order]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'required|integer',
            'notes'   => 'nullable|string',
            'items'   => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity'   => 'required|integer|min:1',
        ]);

        $userCheck = Http::get(
            env('USER_SERVICE_URL') . "/api/internal/users/{$validated['user_id']}/validate"
        );

        if (! $userCheck->successful() || ! $userCheck->json('valid')) {
            return response()->json([
                'message' => 'User tidak valid atau tidak aktif.',
            ], 422);
        }

        $itemsData   = [];
        $totalPrice  = 0;

        foreach ($validated['items'] as $item) {
            $gqlResponse = Http::post(
                env('PRODUCT_SERVICE_URL') . '/graphql',
                [
                    'query' => "{ product(id: {$item['product_id']}) { id name price stock is_active } }",
                ]
            );

            $product = $gqlResponse->json('data.product');

            if (! $product) {
                return response()->json([
                    'message' => "Produk ID {$item['product_id']} tidak ditemukan.",
                ], 422);
            }

            if (! $product['is_active']) {
                return response()->json([
                    'message' => "Produk '{$product['name']}' tidak aktif.",
                ], 422);
            }

            if ($product['stock'] < $item['quantity']) {
                return response()->json([
                    'message' => "Stok '{$product['name']}' tidak mencukupi. Tersedia: {$product['stock']}",
                ], 422);
            }

            $subtotal     = $product['price'] * $item['quantity'];
            $totalPrice  += $subtotal;

            $itemsData[] = [
                'product_id'   => $product['id'],
                'product_name' => $product['name'],
                'price'        => $product['price'],
                'quantity'     => $item['quantity'],
                'subtotal'     => $subtotal,
            ];
        }

        $order = DB::transaction(function () use ($validated, $itemsData, $totalPrice) {
            $order = Order::create([
                'user_id'     => $validated['user_id'],
                'total_price' => $totalPrice,
                'status'      => 'pending',
                'notes'       => $validated['notes'] ?? null,
            ]);

            foreach ($itemsData as $item) {
                $order->items()->create($item);
            }

            return $order;
        });

        foreach ($itemsData as $item) {
            Http::post(env('PRODUCT_SERVICE_URL') . '/graphql', [
                'query' => "mutation {
                    decrementStock(product_id: {$item['product_id']}, quantity: {$item['quantity']}) {
                        product_id stock
                    }
                }",
            ]);
        }

        PublishOrderEventJob::dispatch('order.created', [
            'order_id'    => $order->id,
            'user_id'     => $order->user_id,
            'total_price' => $order->total_price,
            'items'       => $itemsData,
        ]);

        return response()->json([
            'message' => 'Order berhasil dibuat',
            'data'    => $order->load('items'),
        ], 201);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,confirmed,processing,shipped,delivered,cancelled',
        ]);

        $order = Order::findOrFail($id);
        $oldStatus = $order->status;
        $order->update(['status' => $validated['status']]);

        PublishOrderEventJob::dispatch('order.status_updated', [
            'order_id'   => $order->id,
            'user_id'    => $order->user_id,
            'old_status' => $oldStatus,
            'new_status' => $validated['status'],
        ]);

        return response()->json([
            'message' => 'Status order diupdate',
            'data'    => $order->fresh('items'),
        ]);
    }

    public function cancel(int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        if ($order->status !== 'pending') {
            return response()->json([
                'message' => 'Order hanya bisa dibatalkan saat status pending.',
            ], 422);
        }

        $order->update(['status' => 'cancelled']);

        foreach ($order->items as $item) {
            Http::post(env('PRODUCT_SERVICE_URL') . '/graphql', [
                'query' => "mutation {
                    incrementStock(product_id: {$item['product_id']}, quantity: {$item['quantity']}) {
                        product_id stock
                    }
                }",
            ]);
        }

        PublishOrderEventJob::dispatch('order.cancelled', [
            'order_id' => $order->id,
            'user_id'  => $order->user_id,
        ]);

        return response()->json([
            'message' => 'Order berhasil dibatalkan',
            'data'    => $order->fresh('items'),
        ]);
    }
}
