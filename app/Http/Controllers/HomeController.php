<?php

namespace App\Http\Controllers;

use App\Enums\StaffPermission;
use App\Events\AppointmentUpdated;
use App\Events\OrderUpdated;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Shop;
use App\Services\Account\SetupGuide;
use App\Services\Booking\DoctorHome;
use App\Services\Reports\HomeOverview;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The first screen of a shop's owner. Everyone else is sent on to where their own work starts.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request, CurrentShop $currentShop, HomeOverview $overview, SetupGuide $guide, DoctorHome $doctors): Response|RedirectResponse
    {
        if ($currentShop->homeRoute() !== 'home') {
            return redirect()->route($currentShop->homeRoute());
        }

        $shop = $currentShop->get();

        if ($currentShop->isClinicDoctor()) {
            return $this->doctorHome($shop, $doctors, $request);
        }

        return Inertia::render('Home/Index', [
            // The overview reloads when an order comes in or changes (see lib/liveOrders).
            'liveVersion' => Inertia::live(fn (): int => 0, on: OrderUpdated::BROADCAST_NAME, channel: new PrivateChannel(OrderUpdated::channelName($shop->id))),
            'overview' => fn (): array => $overview->for($shop),
            'setup' => fn (): ?array => $guide->progress($shop),
        ]);
    }

    /**
     * A clinic doctor's own home: a greeting, today's visits and a way to book one.
     */
    private function doctorHome(Shop $shop, DoctorHome $doctors, Request $request): Response
    {
        $doctor = Doctor::query()->where('user_id', $request->user()->id)->first();
        $currentShop = app(CurrentShop::class);

        return Inertia::render('Home/Doctor', [
            // The page reloads its own props when a visit changes anywhere in the clinic.
            'liveVersion' => Inertia::live(fn (): int => 0, on: AppointmentUpdated::BROADCAST_NAME, channel: new PrivateChannel(AppointmentUpdated::channelName($shop->id))),
            'today' => $doctor === null ? null : fn (): array => $doctors->for($shop, $doctor),
            'canBook' => $doctor !== null && $request->user()->can('create', Appointment::class) && $currentShop->allows(StaffPermission::OwnVisits),
        ]);
    }
}
