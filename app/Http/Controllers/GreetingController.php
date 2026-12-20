<?php

namespace App\Http\Controllers;

use App\Services\Booking\DailyGreeting;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\Response;

class GreetingController extends Controller
{
    /**
     * The doctor has read today's greeting: it does not come back until tomorrow.
     */
    public function seen(CurrentShop $currentShop, DailyGreeting $greeting): Response
    {
        $shop = $currentShop->get();
        $member = $currentShop->membership();

        if ($shop !== null && $member !== null && $currentShop->isClinicDoctor()) {
            $greeting->markSeen($shop, $member);
        }

        return response()->noContent();
    }
}
