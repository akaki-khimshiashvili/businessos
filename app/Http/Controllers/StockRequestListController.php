<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockRequest;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\StockRequests;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Waiting for restock": every buyer who asked for a sold-out size, across the catalog, with how to reach them. Where
 * the assistant cannot message them, the owner still knows who they are, so no buyer is lost.
 */
class StockRequestListController extends Controller
{
    /** all; sold out: still waiting; back: back in stock and still to be told by the team. */
    public const FILTERS = ['all', 'soldout', 'back'];

    public function __invoke(Request $request, StockRequests $stockRequests): Response
    {
        Gate::authorize('viewAny', Product::class);

        $filter = in_array($request->string('show')->toString(), self::FILTERS, true) ? $request->string('show')->toString() : 'all';

        $requests = StockRequest::query()
            ->with([...StockRequests::presentWith(), 'product:id,name,image_path,is_active'])
            ->when($filter === 'soldout', fn (Builder $query) => $query->whereNull('restocked_at'))
            ->when($filter === 'back', fn (Builder $query) => $this->needsTeam($query))
            ->latest()
            ->limit(300)
            ->get();

        $rows = collect($stockRequests->present($requests));

        $products = $requests->pluck('product')->filter()->unique('id')->map(fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'imageUrl' => ProductService::imageUrl($product),
            'editUrl' => route('products.edit', $product->id),
            'waiting' => $rows->where('productId', $product->id)->values()->all(),
        ])->values()->all();

        return Inertia::render('Customers/Waiting', [
            'filter' => $filter,
            'groups' => $products,
            'counts' => [
                'all' => StockRequest::query()->count(),
                'soldout' => StockRequest::query()->whereNull('restocked_at')->count(),
                'back' => $this->needsTeam(StockRequest::query())->count(),
            ],
        ]);
    }

    /**
     * Back in stock, nobody told them yet, and they did not say "no thanks".
     *
     * @param  Builder<StockRequest>  $query
     * @return Builder<StockRequest>
     */
    private function needsTeam(Builder $query): Builder
    {
        return $query->whereNotNull('restocked_at')
            ->whereNull('told_at')
            ->where(fn (Builder $query) => $query->whereNull('wants_reminder')->orWhere('wants_reminder', true));
    }
}
