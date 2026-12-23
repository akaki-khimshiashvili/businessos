<?php

namespace App\Services\Money;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\Shop;
use App\Models\VisitTotal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind the Money screens of a booking business: the whole business, or one doctor or specialist.
 * Must run with the shop as the current shop (queries are tenant-scoped; unverified website bookings never count).
 *
 * Periods and days are on the business's own clock. Definitions, by the visit's start (all amounts in minor units):
 * - Income: the price of completed visits.
 * - No-show loss: the price of visits the patient did not come to.
 * - Unmarked: visits already over that nobody marked (still pending, confirmed or arrived).
 * - Expected: the same statuses for visits that have not ended yet.
 * - Visits deleted after a month (VisitHistory) are counted from the numbers kept of each day.
 * - Profit: income − expenses (the business: all of them; one doctor: only theirs).
 */
class BookingFinanceReport
{
    private const SERVICES_LIMIT = 10;

    private const VISITS_LIMIT = 5;

    public function __construct(private FinanceReport $finance) {}

    /**
     * @param  Doctor|null  $doctor  Only this doctor's numbers; null: the whole business
     * @param  bool  $withCosts  Whether the viewer may see expenses and profit
     * @param  int|null  $myDoctorId  The viewer's own doctor profile, if any
     * @return array<string, mixed>
     */
    public function build(Shop $shop, string $range, int $offset, CarbonImmutable $now, ?Doctor $doctor, bool $withCosts, ?int $myDoctorId): array
    {
        $localNow = $now->setTimezone($shop->timezone());
        [$from, $to] = $this->finance->bounds($range, $offset, $localNow);
        [$previousFrom, $previousTo] = $this->finance->bounds($range, $offset + 1, $localNow);

        $totals = $this->totals($from, $to, $now, $doctor);
        $costs = $withCosts ? $this->costs($from, $to, $doctor) : collect();
        $summary = $this->summary($totals, $withCosts ? (int) $costs->sum() : null);

        $previous = $this->summary(
            $this->totals($previousFrom, $previousTo, $now, $doctor),
            $withCosts ? (int) $this->costs($previousFrom, $previousTo, $doctor)->sum() : null,
        );
        $today = $this->summary($this->totals($localNow->startOfDay(), $localNow->endOfDay(), $now, $doctor), null);
        $business = $doctor === null;

        return [
            'range' => $range,
            'offset' => $offset,
            'label' => $this->finance->label($range, $from, $to),
            'isCurrent' => $offset === 0,
            'summary' => $summary,
            'previous' => ['income' => $previous['income'], 'visits' => $previous['visits'], 'noShowLoss' => $previous['noShowLoss'], 'profit' => $previous['profit']],
            'today' => ['income' => $today['income'], 'visits' => $today['visits'], 'expected' => $today['expected']],
            'series' => $this->series($shop, $range, $from, $to, $localNow, $doctor),
            'services' => $this->services($from, $to, $doctor),
            'doctors' => $business ? $this->doctors($totals, $costs, $myDoctorId) : null,
            // Costs that belong to no doctor are grouped under the empty key.
            'sharedCosts' => $business && $withCosts ? (int) $costs->get('', 0) : null,
            'expensesByCategory' => $withCosts ? $this->finance->expensesByCategory($from, $to, $doctor?->id) : null,
            'fixedCosts' => $withCosts ? $this->finance->fixedCosts(CarbonImmutable::parse($localNow->toDateString()), $doctor?->id) : null,
            'unmarkedVisits' => $this->visitList($shop, $this->unmarked($this->visitsBetween($from, $to, $doctor), $now)->orderBy('starts_at')->orderBy('id')),
            'noShowVisits' => $this->visitList($shop, $this->visitsBetween($from, $to, $doctor)->where('status', AppointmentStatus::NoShow)->orderByDesc('starts_at')->orderByDesc('id')),
        ];
    }

    /**
     * @return Builder<Appointment>
     */
    private function visitsBetween(CarbonImmutable $from, CarbonImmutable $to, ?Doctor $doctor): Builder
    {
        $appTimezone = (string) config('app.timezone');

        return Appointment::query()
            ->whereBetween('starts_at', [$from->setTimezone($appTimezone), $to->setTimezone($appTimezone)])
            ->when($doctor !== null, fn (Builder $query) => $query->where('doctor_id', $doctor->id));
    }

    /**
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    private function unmarked(Builder $query, CarbonImmutable $now): Builder
    {
        return $query->whereIn('status', $this->openStatuses())->where('ends_at', '<', $now->setTimezone((string) config('app.timezone')));
    }

    /**
     * Visits that are neither done, missed nor cancelled.
     *
     * @return list<AppointmentStatus>
     */
    private function openStatuses(): array
    {
        return [AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::Arrived];
    }

    /**
     * Counts and sums per doctor, in one query.
     *
     * @return Collection<int|string, \stdClass>
     */
    private function totals(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now, ?Doctor $doctor): Collection
    {
        $moment = $now->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        $completed = "status = '".AppointmentStatus::Completed->value."'";
        $noShow = "status = '".AppointmentStatus::NoShow->value."'";
        $cancelled = "status = '".AppointmentStatus::Cancelled->value."'";
        $open = 'status in ('.implode(', ', array_map(fn (AppointmentStatus $status): string => "'{$status->value}'", $this->openStatuses())).')';

        $live = $this->visitsBetween($from, $to, $doctor)
            ->selectRaw(
                "doctor_id,
                count(*) filter (where {$completed}) as visits,
                coalesce(sum(price) filter (where {$completed}), 0) as income,
                count(price) filter (where {$completed}) as priced,
                count(*) filter (where {$noShow}) as no_shows,
                coalesce(sum(price) filter (where {$noShow}), 0) as no_show_loss,
                count(*) filter (where {$cancelled}) as cancelled,
                count(*) filter (where {$open} and ends_at < ?) as unmarked,
                coalesce(sum(price) filter (where {$open} and ends_at < ?), 0) as unmarked_amount,
                count(*) filter (where {$open} and ends_at >= ?) as expected_visits,
                coalesce(sum(price) filter (where {$open} and ends_at >= ?), 0) as expected",
                [$moment, $moment, $moment, $moment],
            )
            ->groupBy('doctor_id')
            ->toBase()
            ->get();

        $kept = $this->keptBetween($from, $to, $doctor)
            ->selectRaw('doctor_id, sum(visits) as visits, sum(income) as income, sum(priced) as priced, sum(no_shows) as no_shows, sum(no_show_loss) as no_show_loss, sum(cancelled) as cancelled,
                0 as unmarked, 0 as unmarked_amount, 0 as expected_visits, 0 as expected')
            ->groupBy('doctor_id')
            ->toBase()
            ->get();

        return $live->concat($kept)->groupBy(fn (object $row): string => (string) $row->doctor_id)
            ->map(fn (Collection $rows): \stdClass => (object) collect((array) $rows->first())->except('doctor_id')->map(fn (mixed $value, string $column): int => (int) $rows->sum($column))->all());
    }

    /**
     * The numbers kept of deleted visits.
     *
     * @return Builder<VisitTotal>
     */
    private function keptBetween(CarbonImmutable $from, CarbonImmutable $to, ?Doctor $doctor): Builder
    {
        return VisitTotal::query()
            ->where('basis', VisitTotal::VISIT)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when($doctor !== null, fn (Builder $query) => $query->where('doctor_id', $doctor->id));
    }

    /**
     * @param  Collection<int|string, \stdClass>  $totals
     * @return array{income: int, visits: int, averageVisit: int, noShows: int, noShowLoss: int, noShowRate: float, cancelled: int, unmarked: int, unmarkedAmount: int, expected: int, expectedVisits: int, withoutPrice: int, expenses: int|null, profit: int|null}
     */
    private function summary(Collection $totals, ?int $expenses): array
    {
        $sum = fn (string $column): int => (int) $totals->sum($column);
        $income = $sum('income');
        $visits = $sum('visits');
        $priced = $sum('priced');
        $noShows = $sum('no_shows');

        return [
            'income' => $income,
            'visits' => $visits,
            'averageVisit' => $priced > 0 ? intdiv($income, $priced) : 0,
            'noShows' => $noShows,
            'noShowLoss' => $sum('no_show_loss'),
            'noShowRate' => $visits + $noShows > 0 ? round($noShows / ($visits + $noShows) * 100, 1) : 0.0,
            'cancelled' => $sum('cancelled'),
            'unmarked' => $sum('unmarked'),
            'unmarkedAmount' => $sum('unmarked_amount'),
            'expected' => $sum('expected'),
            'expectedVisits' => $sum('expected_visits'),
            'withoutPrice' => $visits - $priced,
            'expenses' => $expenses,
            'profit' => $expenses === null ? null : $income - $expenses,
        ];
    }

    /**
     * Expenses of the period per doctor; those of the whole business are under the empty key. Expense dates are plain
     * dates, so they are compared with the period's local dates.
     *
     * @return Collection<int|string, mixed>
     */
    private function costs(CarbonImmutable $from, CarbonImmutable $to, ?Doctor $doctor): Collection
    {
        return Expense::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when($doctor !== null, fn (Builder $query) => $query->where('doctor_id', $doctor->id))
            ->selectRaw('doctor_id, sum(amount) as amount')
            ->groupBy('doctor_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->doctor_id ?? '' => (int) $row->amount]);
    }

    /**
     * Income and completed visits per day, or per month for a year.
     *
     * @return list<array{key: string, label: string, income: int, visits: int, isFuture: bool}>
     */
    private function series(Shop $shop, string $range, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $localNow, ?Doctor $doctor): array
    {
        $unit = $range === 'year' ? 'month' : 'day';
        $pattern = $unit === 'month' ? 'YYYY-MM' : 'YYYY-MM-DD';
        $pdo = DB::connection()->getPdo();
        $local = '(starts_at at time zone '.$pdo->quote((string) config('app.timezone')).') at time zone '.$pdo->quote($shop->timezone());

        $rows = $this->visitsBetween($from, $to, $doctor)
            ->where('status', AppointmentStatus::Completed)
            ->selectRaw("to_char({$local}, '{$pattern}') as bucket, count(*) as visits, coalesce(sum(price), 0) as income")
            ->groupByRaw('1')
            ->toBase()
            ->get()
            ->keyBy('bucket');
        $kept = $this->keptBetween($from, $to, $doctor)
            ->selectRaw("to_char(date, '{$pattern}') as bucket, sum(visits) as visits, sum(income) as income")
            ->groupByRaw('1')
            ->toBase()
            ->get()
            ->keyBy('bucket');

        $points = [];

        for ($date = $from; $date->lte($to); $date = $unit === 'month' ? $date->addMonth() : $date->addDay()) {
            $key = $date->format($unit === 'month' ? 'Y-m' : 'Y-m-d');

            $points[] = [
                'key' => $key,
                'label' => $this->finance->pointLabel($range, $date),
                'income' => (int) ($rows->get($key)->income ?? 0) + (int) ($kept->get($key)->income ?? 0),
                'visits' => (int) ($rows->get($key)->visits ?? 0) + (int) ($kept->get($key)->visits ?? 0),
                'isFuture' => $date->gt($localNow),
            ];
        }

        return $points;
    }

    /**
     * @return list<array{name: string|null, visits: int, income: int}>
     */
    private function services(CarbonImmutable $from, CarbonImmutable $to, ?Doctor $doctor): array
    {
        $live = $this->visitsBetween($from, $to, $doctor)
            ->where('status', AppointmentStatus::Completed)
            ->selectRaw('service_name as name, count(*) as visits, coalesce(sum(price), 0) as income')
            ->groupBy('service_name')
            ->toBase()
            ->get();
        $kept = $this->keptBetween($from, $to, $doctor)
            ->where('visits', '>', 0)
            ->selectRaw('label as name, sum(visits) as visits, sum(income) as income')
            ->groupBy('label')
            ->toBase()
            ->get();

        return $live->concat($kept)->groupBy(fn (object $row): string => (string) $row->name)
            ->map(fn (Collection $rows): array => ['name' => $rows->first()->name, 'visits' => (int) $rows->sum('visits'), 'income' => (int) $rows->sum('income')])
            ->sortBy([['income', 'desc'], ['visits', 'desc'], ['name', 'asc']])
            ->take(self::SERVICES_LIMIT)
            ->values()
            ->all();
    }

    /**
     * Every active doctor, plus inactive ones with visits or costs in the period, best income first.
     *
     * @param  Collection<int|string, \stdClass>  $totals
     * @param  Collection<int|string, mixed>  $costs
     * @return list<array{id: int, name: string, specialty: string|null, photoUrl: string|null, isActive: bool, isMe: bool, income: int, visits: int, noShows: int, noShowLoss: int, costs: int, left: int}>
     */
    private function doctors(Collection $totals, Collection $costs, ?int $myDoctorId): array
    {
        return Doctor::query()->get()
            ->filter(fn (Doctor $doctor): bool => $doctor->is_active || $totals->has($doctor->id) || $costs->has($doctor->id))
            ->map(function (Doctor $doctor) use ($totals, $costs, $myDoctorId): array {
                $row = $totals->get($doctor->id);
                $income = (int) ($row->income ?? 0);
                $spent = (int) $costs->get($doctor->id, 0);

                return [
                    'id' => $doctor->id,
                    'name' => $doctor->name,
                    'specialty' => $doctor->specialty,
                    'photoUrl' => $doctor->profileForPage()['photoUrl'],
                    'isActive' => $doctor->is_active,
                    'isMe' => $doctor->id === $myDoctorId,
                    'income' => $income,
                    'visits' => (int) ($row->visits ?? 0),
                    'noShows' => (int) ($row->no_shows ?? 0),
                    'noShowLoss' => (int) ($row->no_show_loss ?? 0),
                    'costs' => $spent,
                    'left' => $income - $spent,
                ];
            })
            ->sortBy([['income', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * @param  Builder<Appointment>  $query
     * @return list<array{id: int, patientName: string, serviceName: string|null, doctorName: string|null, date: string, time: string, price: int|null}>
     */
    private function visitList(Shop $shop, Builder $query): array
    {
        return $query->with('doctor:id,name')->limit(self::VISITS_LIMIT)->get()
            ->map(function (Appointment $visit) use ($shop): array {
                $start = $visit->starts_at->toImmutable()->setTimezone($shop->timezone());

                return [
                    'id' => $visit->id,
                    'patientName' => $visit->patient_name,
                    'serviceName' => $visit->service_name,
                    'doctorName' => $visit->doctor?->name,
                    'date' => $start->toDateString(),
                    'time' => $start->format('H:i'),
                    'price' => $visit->price,
                ];
            })
            ->all();
    }
}
