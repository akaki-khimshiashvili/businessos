<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockRequest;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The waiting lists carry buyers' names and phones: only people with Customers see them, and only people with Chats may
| write to a buyer.
*/

it('hides who is waiting from staff without Customers and Chats', function () {
    [, $shop] = ownerWithShop();
    $request = inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 3]);

        return StockRequest::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id, 'restocked_at' => now()]);
    });
    $staff = staffWith($shop, ['products' => true, 'customers' => false, 'chats' => false]);

    $this->actingAs($staff)->get(route('customers.waiting'))->assertForbidden();
    $this->actingAs($staff)->get(route('products.index'))->assertInertia(fn (Assert $page) => $page->where('waitingCount', 0));
    $this->actingAs($staff)->get(route('products.edit', $request->product_id))->assertInertia(fn (Assert $page) => $page->where('waiting', []));
    $this->actingAs($staff)->post(route('stock-requests.tell', $request->id))->assertForbidden();

    expect($request->fresh()->told_at)->toBeNull();
});
