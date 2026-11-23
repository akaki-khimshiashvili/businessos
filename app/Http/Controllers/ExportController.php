<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Exports\MoneyExport;
use App\Services\Exports\OrdersExport;
use App\Services\Money\FinanceReport;
use App\Services\Orders\OrderListFilters;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Excel downloads: the order list (whole team; cost and profit columns for the owner) and the money report (owner).
 */
class ExportController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function orders(Request $request, OrdersExport $export): BinaryFileResponse
    {
        Gate::authorize('viewAny', Order::class);

        $filters = $request->validate(OrderListFilters::rules());
        $shop = $this->currentShop->get() ?? abort(404);
        $path = $export->build($filters, $request->user()?->can('viewFinancials', $shop) ?? false);

        return $this->download($path, __('orders').'-'.now()->format('Y-m-d').'.xlsx');
    }

    public function money(Request $request, MoneyExport $export): BinaryFileResponse
    {
        Gate::authorize('viewFinancials', $this->currentShop->get() ?? abort(404));

        $data = $request->validate([
            'range' => ['nullable', Rule::in(FinanceReport::RANGES)],
            'offset' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);

        $result = $export->build($data['range'] ?? 'month', (int) ($data['offset'] ?? 0), CarbonImmutable::now());

        return $this->download($result['path'], __('money').'-'.$result['from']->format('Y-m-d').'-'.$result['to']->format('Y-m-d').'.xlsx');
    }

    private function download(string $path, string $name): BinaryFileResponse
    {
        return response()
            ->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }
}
