<?php

namespace App\Services\Profile;

use App\Jobs\ImportBusinessProfile;
use App\Models\ProfileDraft;
use App\Models\Shop;
use App\Support\ShopTime;
use Illuminate\Support\Facades\DB;

/**
 * How many times a business may have the AI read its accounts and website this calendar month (on its own clock). Only a
 * read that ends in a draft counts. The count is kept in the shop's settings, always read and written on a fresh row.
 */
class FetchAllowance
{
    /** A read that has not finished after this long is taken for dead and no longer blocks a new one. */
    private const STALE_AFTER_MINUTES = 10;

    public function limit(): int
    {
        return (int) config('businessos.profile_import.per_month');
    }

    public function left(Shop $shop): int
    {
        return max(0, $this->limit() - $this->used(Shop::query()->findOrFail($shop->id)));
    }

    /**
     * @return array{left: int, limit: int}
     */
    public function props(Shop $shop): array
    {
        return ['left' => $this->left($shop), 'limit' => $this->limit()];
    }

    public function usedUpMessage(): string
    {
        return __('You have used all :limit fetches for this month. They renew on the 1st.', ['limit' => $this->limit()]);
    }

    /**
     * Starts reading the business's accounts, unless the month's fetches are used up or a read is already running. The
     * shop's row is locked, so two clicks at once start one read. Runs inside the shop.
     *
     * @return string|null Why it did not start
     */
    public function start(Shop $shop): ?string
    {
        $refusal = DB::transaction(function () use ($shop): ?string {
            $locked = Shop::query()->lockForUpdate()->findOrFail($shop->id);
            $draft = ProfileDraft::current();

            if ($draft?->status === ProfileDraft::READING && $draft->updated_at->gt(now()->subMinutes(self::STALE_AFTER_MINUTES))) {
                return __('We are already reading your accounts. This takes a minute.');
            }

            if ($this->used($locked) >= $this->limit()) {
                return $this->usedUpMessage();
            }

            ProfileDraft::begin();

            return null;
        });

        if ($refusal === null) {
            ImportBusinessProfile::dispatch($shop->id);
        }

        return $refusal;
    }

    /**
     * Counts one finished read against this month.
     */
    public function record(Shop $shop): void
    {
        DB::transaction(function () use ($shop): void {
            $locked = Shop::query()->lockForUpdate()->findOrFail($shop->id);

            $locked->update(['settings' => [...($locked->settings ?? []), 'profile_fetches' => [
                'month' => $this->month($locked),
                'count' => $this->used($locked) + 1,
            ]]]);
        });
    }

    private function used(Shop $shop): int
    {
        $fetches = $shop->settings['profile_fetches'] ?? null;

        return is_array($fetches) && ($fetches['month'] ?? null) === $this->month($shop) ? (int) ($fetches['count'] ?? 0) : 0;
    }

    private function month(Shop $shop): string
    {
        return ShopTime::now($shop)->format('Y-m');
    }
}
