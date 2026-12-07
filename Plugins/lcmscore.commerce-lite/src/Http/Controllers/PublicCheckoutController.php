<?php

declare(strict_types=1);

namespace Plugins\CommerceLite\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Plugins\CommerceLite\Exceptions\InsufficientStockException;
use Plugins\CommerceLite\Models\Order;
use Plugins\CommerceLite\Models\OrderItem;
use Plugins\CommerceLite\Models\Product;
use Plugins\CommerceLite\Services\CartService;

class PublicCheckoutController extends Controller
{
    /**
     * Display checkout order form.
     */
    public function index(CartService $cart): View|RedirectResponse
    {
        if ($cart->isEmpty()) {
            return redirect('/cart')->with('commerce_error', 'Votre panier est vide.');
        }

        $items = $cart->items();
        $total = $cart->total();

        return view('commerce::public.checkout', compact('items', 'total'));
    }

    /**
     * Process checkout and create confirmed order.
     */
    public function process(Request $request, CartService $cart): RedirectResponse
    {
        if ($cart->isEmpty()) {
            return redirect('/cart')->with('commerce_error', 'Votre panier est vide.');
        }

        $request->validate([
            'customer_name' => 'required|string|max:100',
            'customer_email' => 'required|email|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'shipping_address' => 'required|string|max:1000',
        ]);

        try {
            $order = $this->placeOrder($request, $cart);
        } catch (InsufficientStockException $e) {
            // Nothing was written: the transaction rolled back.
            return redirect('/cart')->with('commerce_error', $e->getMessage());
        }

        // Clear cart
        $cart->clear();

        return redirect('/checkout/success/'.$order->order_number);
    }

    /**
     * Create the order atomically (P9-T10 / ADR-0014): the cart's products are
     * locked (SELECT … FOR UPDATE, in id order to avoid deadlocks), stock and
     * availability are re-checked, prices and total are taken from the locked
     * rows, and each stock decrement is conditional.
     *
     * @throws InsufficientStockException
     */
    private function placeOrder(Request $request, CartService $cart): Order
    {
        return DB::transaction(function () use ($request, $cart): Order {
            $quantities = [];
            foreach ($cart->items() as $item) {
                $quantities[$item['product']->id] = $item['quantity'];
            }
            ksort($quantities);

            /** @var \Illuminate\Database\Eloquent\Collection<int, Product> $locked */
            $locked = Product::query()
                ->whereIn('id', array_keys($quantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = [];
            $total = 0;
            foreach ($quantities as $productId => $quantity) {
                $product = $locked->get($productId);
                if (! $product instanceof Product || ! $product->is_active) {
                    throw InsufficientStockException::unavailable();
                }
                if ($product->stock < $quantity) {
                    throw InsufficientStockException::forProduct($product->name, $quantity, $product->stock);
                }

                $lines[] = ['product' => $product, 'quantity' => $quantity, 'subtotal' => $product->price * $quantity];
                $total += $product->price * $quantity;
            }

            $rawName = $request->input('customer_name');
            $customerName = is_string($rawName) ? trim($rawName) : '';

            $rawEmail = $request->input('customer_email');
            $customerEmail = is_string($rawEmail) ? mb_strtolower(trim($rawEmail)) : '';

            $rawPhone = $request->input('customer_phone');
            $customerPhone = is_string($rawPhone) && trim($rawPhone) !== '' ? trim($rawPhone) : null;

            $rawAddress = $request->input('shipping_address');
            $shippingAddress = is_string($rawAddress) ? trim($rawAddress) : '';

            /** @var Order $order */
            $order = Order::create([
                'order_number' => Order::generateOrderNumber(),
                'customer_name' => $customerName,
                'customer_email' => $customerEmail,
                'customer_phone' => $customerPhone,
                'shipping_address' => $shippingAddress,
                'total_amount' => $total,
                'status' => 'paid',
                'payment_method' => 'stripe_checkout',
                'paid_at' => now(),
            ]);

            foreach ($lines as $line) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'price' => $line['product']->price,
                    'quantity' => $line['quantity'],
                    'total' => $line['subtotal'],
                ]);

                // Conditional decrement: never below zero, even under concurrency.
                if (! $line['product']->reduceStock($line['quantity'])) {
                    throw InsufficientStockException::forProduct($line['product']->name, $line['quantity'], (int) $line['product']->fresh()?->stock);
                }
            }

            return $order;
        });
    }

    /**
     * Display order success confirmation page.
     */
    public function success(string $orderNumber): View
    {
        /** @var Order|null $order */
        $order = Order::query()->with('items')->where('order_number', $orderNumber)->first();

        if ($order === null) {
            abort(404, 'Commande introuvable.');
        }

        return view('commerce::public.success', compact('order'));
    }
}
