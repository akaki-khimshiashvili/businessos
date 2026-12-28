<?php

namespace App\Services\Leads;

use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\LeadStage;
use App\Enums\ShopType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * How likely a buyer is to order in the next days, from the signals they showed: 0–100, and the level the owner sees.
 *
 * Points add up inside a group to the group's limit, and fade with silence: a price question soon, a given address
 * slowly. Questions alone never make a new buyer hot; that takes a sign of being ready to buy. Only arithmetic: nothing
 * is read or saved here.
 */
class LeadRanker
{
    /** Points of each signal. */
    private const POINTS = [
        'wants_to_order' => 40, 'asks_payment' => 40, 'asks_instalments' => 40, 'gave_phone' => 35, 'gave_address' => 35, 'has_deadline' => 15,
        'chose_product' => 20, 'named_product' => 10, 'asks_delivery' => 15, 'asks_size' => 12, 'asks_details' => 10, 'asks_price' => 8,
        'bought_before' => 10, 'due_to_order' => 10,
        'from_ad' => 5, 'keeps_replying' => 5,
        'too_expensive' => -15, 'delivery_too_expensive' => -10, 'just_looking' => -20, 'will_think' => -10, 'size_unavailable' => -10,
    ];

    /**
     * Where a signal says more or less than in a clothing shop: a cake or flowers are needed for a day and jewelry is often a gift, while
     * instalments are an early question about a phone or a sofa.
     */
    private const POINTS_IN = [
        'food' => ['has_deadline' => 30],
        'jewelry' => ['has_deadline' => 20],
        'electronics' => ['asks_instalments' => 25],
        'home' => ['asks_instalments' => 25],
        'other' => ['has_deadline' => 20],
    ];

    /** Price, size (or details) and delivery together say more than each alone. */
    private const ALL_QUESTIONS = 15;

    /** The most each group can add (doubts: take away). */
    private const LIMITS = ['ready' => 70, 'interest' => 45, 'history' => 15, 'activity' => 10, 'doubts' => -30];

    /** Fades slower (above 1) or faster than the shop's usual pace. */
    private const PACE = ['asks_price' => 0.5, 'gave_phone' => 2.0, 'gave_address' => 2.0, 'wants_to_order' => 1.5, 'asks_payment' => 1.5];

    /** Food is decided in a day, but a day it is needed for stays. */
    private const PACE_IN = ['food' => ['has_deadline' => 3.0]];

    /**
     * @param  array<string, array{at: string, comment?: bool}>  $signals
     * @param  CarbonInterface  $now  The moment to judge at (when the buyer waits for the shop: since when, so they do not cool)
     */
    public function score(array $signals, ShopType $type, CarbonInterface $now): int
    {
        if ($this->dropped($signals)) {
            return 0;
        }

        $groups = [];

        foreach ($signals as $value => $seen) {
            $signal = LeadSignal::tryFrom($value);

            if ($signal === null || ! isset(self::POINTS[$value])) {
                continue;
            }

            $groups[$signal->group()] = ($groups[$signal->group()] ?? 0) + (self::POINTS_IN[$type->value][$value] ?? self::POINTS[$value]) * $this->weight($signal, $seen, $type, $now);
        }

        $about = isset($signals['asks_size']) ? 'asks_size' : 'asks_details';
        $questions = array_intersect_key($signals, ['asks_price' => true, $about => true, 'asks_delivery' => true]);

        if (count($questions) === 3) {
            $groups['interest'] += self::ALL_QUESTIONS * min(array_map(
                fn (string $value): float => $this->weight(LeadSignal::from($value), $questions[$value], $type, $now),
                array_keys($questions),
            ));
        }

        $total = 0.0;

        foreach ($groups as $group => $points) {
            $total += $group === 'doubts' ? max($points, self::LIMITS[$group]) : min($points, self::LIMITS[$group]);
        }

        // Having bought before says something only about someone who wants something now.
        if (($groups['ready'] ?? 0) + ($groups['interest'] ?? 0) <= 0) {
            return 0;
        }

        return (int) round(max(0, min(100, $total)));
    }

    public function level(int $score): LeadLevel
    {
        return match (true) {
            $score >= (int) config('businessos.leads.hot') => LeadLevel::Hot,
            $score >= (int) config('businessos.leads.warm') => LeadLevel::Warm,
            default => LeadLevel::Cold,
        };
    }

    /**
     * @param  array<string, array{at: string, comment?: bool}>  $signals
     */
    public function stage(array $signals): LeadStage
    {
        $has = fn (LeadSignal ...$any): bool => array_any($any, fn (LeadSignal $signal): bool => isset($signals[$signal->value]));

        return match (true) {
            $has(LeadSignal::GavePhone, LeadSignal::GaveAddress) => LeadStage::Details,
            $has(LeadSignal::WantsToOrder, LeadSignal::AsksPayment) => LeadStage::Ready,
            $has(LeadSignal::ChoseProduct, LeadSignal::NamedProduct) => LeadStage::Choosing,
            default => LeadStage::Asking,
        };
    }

    /**
     * Never a buyer, or said no and has not asked for anything since.
     *
     * @param  array<string, array{at: string, comment?: bool}>  $signals
     */
    public function dropped(array $signals): bool
    {
        $stoppedAt = collect([LeadSignal::Refuses, LeadSignal::NotABuyer])
            ->map(fn (LeadSignal $signal): ?string => $signals[$signal->value]['at'] ?? null)
            ->filter()
            ->map(fn (string $at): CarbonImmutable => CarbonImmutable::parse($at))
            ->max();

        return $stoppedAt !== null && ! collect($signals)
            ->filter(fn (array $seen, string $value): bool => LeadSignal::tryFrom($value)?->isBuying() === true)
            ->contains(fn (array $seen): bool => CarbonImmutable::parse($seen['at'])->gt($stoppedAt));
    }

    /**
     * What is left of a signal: half after the shop type's pace (config businessos.leads.half_life_days), and half from the
     * start when it was only a comment under a post. What they bought before does not fade.
     *
     * @param  array{at: string, comment?: bool}  $seen
     */
    private function weight(LeadSignal $signal, array $seen, ShopType $type, CarbonInterface $now): float
    {
        $start = ($seen['comment'] ?? false) ? 0.5 : 1.0;

        if ($signal->group() === 'history') {
            return $start;
        }

        $halfLife = (float) config("businessos.leads.half_life_days.{$type->value}", 4) * (self::PACE_IN[$type->value][$signal->value] ?? self::PACE[$signal->value] ?? 1.0);
        $days = max(0, $now->getTimestamp() - CarbonImmutable::parse($seen['at'])->getTimestamp()) / 86400;

        return $start * 0.5 ** ($days / $halfLife);
    }
}
