<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Events\AppointmentUpdated;
use App\Models\Appointment;
use App\Models\Scopes\ShopScope;
use App\Models\Scopes\VerifiedBookingScope;
use App\Models\Shop;
use App\Models\VisitTotal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What happens to visits once their day is over, for every business that takes appointments. Days are on the business's
 * own clock.
 *
 * - At midnight the visits nobody marked are marked as done. They stay in the calendar as history.
 * - A month later they are deleted with the people's details; only each day's numbers are kept (VisitTotal), so income
 *   and booking statistics stay right. A clinic also keeps what each patient had done, when and by whom (ServiceRecord),
 *   for the next consultation: not the notes, price, phone number or time.
 */
class VisitHistory
{
    /**
     * Marks the visits of days that are over and were left unmarked as done. Nobody is notified.
     */
    public function finishDays(): int
    {
        $finished = 0;

        foreach ($this->shopsWith(fn (Builder $query) => $this->unmarked($query)->where('ends_at', '<=', now())) as $shop) {
            $visits = $this->unmarked($this->visitsOf($shop))->where('ends_at', '<=', $this->midnight($shop))->pluck('id');

            if ($visits->isEmpty()) {
                continue;
            }

            // Asked again in the update itself: someone may have pressed "Did not come" this very moment.
            $finished += $this->unmarked($this->visitsOf($shop))->whereKey($visits)->update(['status' => AppointmentStatus::Completed, 'attention' => null]);
            AppointmentUpdated::dispatch($shop->id, (int) $visits->first());
        }

        return $finished;
    }

    /**
     * Deletes visits that ended longer ago than the retention period, keeping each day's numbers.
     */
    public function deleteOld(): int
    {
        // Nothing is counted while still unmarked.
        $this->finishDays();

        $days = (int) config('businessos.legal.retention.visit_days');
        $deleted = 0;

        foreach ($this->shopsWith(fn (Builder $query) => $query->where('ends_at', '<', now()->subDays($days))) as $shop) {
            $until = $this->midnight($shop)->subDays($days);

            $deleted += DB::transaction(function () use ($shop, $until): int {
                $ids = $this->visitsOf($shop)->where('ends_at', '<', $until)->lockForUpdate()->pluck('id')->all();

                foreach (array_chunk($ids, 1000) as $chunk) {
                    $this->keepNumbers($shop, $chunk, VisitTotal::VISIT, 'starts_at', 'service_name');
                    $this->keepNumbers($shop, $chunk, VisitTotal::BOOKING, 'created_at', 'source');

                    if ($shop->isClinic()) {
                        $this->keepServices($shop, $chunk);
                    }

                    $this->visitsOf($shop)->whereKey($chunk)->delete();
                }

                return count($ids);
            });
        }

        return $deleted;
    }

    /**
     * @param  list<int>  $ids
     */
    private function keepNumbers(Shop $shop, array $ids, string $basis, string $moment, string $label): void
    {
        $completed = "status = '".AppointmentStatus::Completed->value."'";
        $noShow = "status = '".AppointmentStatus::NoShow->value."'";
        $cancelled = "status = '".AppointmentStatus::Cancelled->value."'";
        $counted = $basis === VisitTotal::VISIT ? $completed : 'true';
        $paid = $basis === VisitTotal::VISIT ? $completed : "not {$cancelled}";
        $day = $this->day($shop, $moment);

        // Website bookings whose number was never verified are no visits: they go without a trace.
        $rows = Appointment::withoutGlobalScope(ShopScope::class)->whereKey($ids)
            ->selectRaw(
                "shop_id, '{$basis}', {$day}, doctor_id, {$label},
                count(*) filter (where {$counted}),
                count(price) filter (where {$paid}),
                coalesce(sum(price) filter (where {$paid}), 0),
                count(*) filter (where {$noShow}),
                coalesce(sum(price) filter (where {$noShow}), 0),
                count(*) filter (where {$cancelled})",
            )
            ->groupByRaw('1, 3, 4, 5')
            ->toBase();

        DB::table('visit_totals')->insertUsing(
            ['shop_id', 'basis', 'date', 'doctor_id', 'label', 'visits', 'priced', 'income', 'no_shows', 'no_show_loss', 'cancelled'],
            $rows,
        );
    }

    /**
     * The finished visits of known patients, one line each.
     *
     * @param  list<int>  $ids
     */
    private function keepServices(Shop $shop, array $ids): void
    {
        $rows = Appointment::withoutGlobalScope(ShopScope::class)->whereKey($ids)
            ->where('appointments.status', AppointmentStatus::Completed)
            ->join('customers', fn (JoinClause $join) => $join->on('customers.id', '=', 'appointments.customer_id')->on('customers.shop_id', '=', 'appointments.shop_id'))
            // Visits from before the owner deleted this person's data leave nothing behind.
            ->where(fn (Builder $query) => $query->whereNull('customers.history_erased_at')->orWhereColumn('appointments.starts_at', '>', 'customers.history_erased_at'))
            ->selectRaw("appointments.shop_id, appointments.customer_id, appointments.doctor_id, {$this->day($shop, 'appointments.starts_at')}, appointments.service_name,
                case when lower(trim(appointments.patient_name)) <> lower(trim(customers.name)) then appointments.patient_name end")
            ->orderBy('appointments.starts_at')
            ->toBase();

        DB::table('service_records')->insertUsing(['shop_id', 'customer_id', 'doctor_id', 'date', 'service_name', 'patient_name'], $rows);
    }

    /**
     * The day of a stored time on the business's own clock, in SQL.
     */
    private function day(Shop $shop, string $column): string
    {
        $pdo = DB::connection()->getPdo();

        return "(({$column} at time zone ".$pdo->quote((string) config('app.timezone')).') at time zone '.$pdo->quote($shop->timezone()).')::date';
    }

    /**
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    private function unmarked(Builder $query): Builder
    {
        return $query->whereIn('status', [AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::Arrived])
            // One waiting for its text message code is no visit yet (bookings:expire-unverified cancels it).
            ->where(fn (Builder $inner) => $inner->whereNull('verification_expires_at')->orWhereNotNull('phone_verified_at'));
    }

    /**
     * @return Builder<Appointment>
     */
    private function visitsOf(Shop $shop): Builder
    {
        return Appointment::withoutGlobalScopes([ShopScope::class, VerifiedBookingScope::class])->where('shop_id', $shop->id);
    }

    /**
     * @param  callable(Builder<Appointment>): mixed  $limit
     * @return iterable<Shop>
     */
    private function shopsWith(callable $limit): iterable
    {
        $visits = Appointment::withoutGlobalScopes([ShopScope::class, VerifiedBookingScope::class])->select('shop_id')->distinct();
        $limit($visits);

        return Shop::query()->whereIn('id', $visits)->lazyById();
    }

    /**
     * The start of today at the business, in the app's time zone like the stored times.
     */
    private function midnight(Shop $shop): CarbonImmutable
    {
        return ClinicTime::at($shop, ClinicTime::today($shop))->setTimezone((string) config('app.timezone'));
    }
}
