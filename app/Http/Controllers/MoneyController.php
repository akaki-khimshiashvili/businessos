<?php

namespace App\Http\Controllers;

use App\Services\Money\FinanceReport;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner-only analytics: profit, revenue, channels, cash on delivery and the yearly turnover limit.
 */
class MoneyController extends Controller
{
    public function index(Request $request, CurrentShop $currentShop, FinanceReport $report): Response
    {
        $shop = $currentShop->get();
        Gate::authorize('viewFinancials', $shop);

        $range = in_array($request->query('range'), FinanceReport::RANGES, true) ? (string) $request->query('range') : 'month';
        $offset = max(0, min(60, $request->integer('offset')));

        return Inertia::render('Money/Index', [
            'report' => $report->build($shop, $range, $offset, CarbonImmutable::now()),
        ]);
    }
}
