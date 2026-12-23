<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\VisitTotal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many bookings were made (by the day they were made, not the day of the visit) today, this week and this month,
 * and who made them: the AI assistant, clients on the website or the team. Each period is compared with the same stretch
 * of the one before ("up to this hour last week"). Bookings cancelled later still count; website bookings whose phone
 * number was never verified do not. Of visits already deleted (VisitHistory) the numbers kept of each day are added.
 */
class BookingStats
{
    /**
     * One business, or one of its doctors. Run with the shop selected.
     *
     * @return array{today: int, week: int, weekBefore: int, month: int, monthBefore: int, monthCancelled: int, sources: list<array{source: string, week: int, month: int, value: int}>}
     */
    public function for(Shop $shop, ?Doctor $doctor = null): array
    {
        return $this->count(
            Appointment::query()->when($doctor !== null, fn (Builder $query) => $query->where('doctor_id', $doctor->id)),
            VisitTotal::query()->when($doctor !== null, fn (Builder $query) => $query->where('doctor_id', $doctor->id)),
            CarbonImmutable::now($shop->timezone()),
        );
    }

    /**
     * Every business together, for the operators: only numbers, and no money, as businesses have different currencies.
     *
     * @return array{today: int, week: int, weekBefore: int, month: int, monthBefore: int, monthCancelled: int, sources: list<array{source: string, week: int, month: int}>, businesses: int}
     */
    public function acrossShops(): array
    {
        $now = CarbonImmutable::now();
        $stats = $this->count(Appointment::withoutGlobalScope(ShopScope::class), VisitTotal::withoutGlobalScope(ShopScope::class), $now);

        return [
            ...$stats,
            'sources' => array_map(fn (array $row): array => ['source' => $row['source'], 'week' => $row['week'], 'month' => $row['month']], $stats['sources']),
            'businesses' => Appointment::withoutGlobalScope(ShopScope::class)->where('created_at', '>=', $now->startOfMonth())->distinct()->count('shop_id'),
        ];
    }

    /**
     * @param  Builder<Appointment>  $bookings
     * @param  Builder<VisitTotal>  $kept
     * @return array{today: int, week: int, weekBefore: int, month: int, monthBefore: int, monthCancelled: int, sources: list<array{source: string, week: int, month: int, value: int}>}
     */
    private function count(Builder $bookings, Builder $kept, CarbonImmutable $now): array
    {
        $stored = fn (CarbonImmutable $moment): string => $moment->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        $month = $stored($now->startOfMonth());
        $weekBefore = $now->subWeek();
        $monthBefore = $now->subMonthNoOverflow();

        $rows = $bookings
            ->where('created_at', '>=', $stored($weekBefore->startOfWeek()->min($monthBefore->startOfMonth())))
            ->selectRaw(
                'source,
                count(*) filter (where created_at >= ?) as today,
                count(*) filter (where created_at >= ?) as week,
                count(*) filter (where created_at between ? and ?) as week_before,
                count(*) filter (where created_at >= ?) as month,
                count(*) filter (where created_at between ? and ?) as month_before,
                count(*) filter (where created_at >= ? and status = ?) as month_cancelled,
                coalesce(sum(price) filter (where created_at >= ? and status <> ?), 0) as value',
                [
                    $stored($now->startOfDay()),
                    $stored($now->startOfWeek()),
                    $stored($weekBefore->startOfWeek()), $stored($weekBefore),
                    $month,
                    $stored($monthBefore->startOfMonth()), $stored($monthBefore),
                    $month, AppointmentStatus::Cancelled->value,
                    $month, AppointmentStatus::Cancelled->value,
                ],
            )
            ->groupBy('source')
            ->toBase()
            ->get();

        $rows = $rows->concat($kept
            ->where('basis', VisitTotal::BOOKING)
            ->where('date', '>=', $weekBefore->startOfWeek()->min($monthBefore->startOfMonth())->toDateString())
            ->selectRaw(
                'label as source,
                coalesce(sum(visits) filter (where date >= ?), 0) as today,
                coalesce(sum(visits) filter (where date >= ?), 0) as week,
                coalesce(sum(visits) filter (where date between ? and ?), 0) as week_before,
                coalesce(sum(visits) filter (where date >= ?), 0) as month,
                coalesce(sum(visits) filter (where date between ? and ?), 0) as month_before,
                coalesce(sum(cancelled) filter (where date >= ?), 0) as month_cancelled,
                coalesce(sum(income) filter (where date >= ?), 0) as value',
                [
                    $now->toDateString(),
                    $now->startOfWeek()->toDateString(),
                    $weekBefore->startOfWeek()->toDateString(), $weekBefore->toDateString(),
                    $now->startOfMonth()->toDateString(),
                    $monthBefore->startOfMonth()->toDateString(), $monthBefore->toDateString(),
                    $now->startOfMonth()->toDateString(),
                    $now->startOfMonth()->toDateString(),
                ],
            )
            ->groupBy('label')
            ->toBase()
            ->get());
        $of = fn (AppointmentSource $source, string $column): int => (int) $rows->where('source', $source->value)->sum($column);

        return [
            'today' => (int) $rows->sum('today'),
            'week' => (int) $rows->sum('week'),
            'weekBefore' => (int) $rows->sum('week_before'),
            'month' => (int) $rows->sum('month'),
            'monthBefore' => (int) $rows->sum('month_before'),
            'monthCancelled' => (int) $rows->sum('month_cancelled'),
            'sources' => array_map(fn (AppointmentSource $source): array => [
                'source' => $source->value,
                'week' => $of($source, 'week'),
                'month' => $of($source, 'month'),
                'value' => $of($source, 'value'),
            ], [AppointmentSource::Assistant, AppointmentSource::Online, AppointmentSource::Staff]),
        ];
    }
}
