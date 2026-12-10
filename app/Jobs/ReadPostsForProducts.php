<?php

namespace App\Jobs;

use App\Models\PostProductScan;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Channels\MetaApiException;
use App\Services\Posts\PostProductReader;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads an account's latest posts for the products they sell, in the background, inside the scan's own shop.
 */
class ReadPostsForProducts implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $scanId) {}

    public function handle(CurrentShop $currentShop, PostProductReader $reader): void
    {
        $scan = $this->scan();

        if ($scan === null || $scan->status !== PostProductScan::READING) {
            return;
        }

        $shop = Shop::query()->findOrFail($scan->shop_id);

        $currentShop->runAs($shop, function () use ($scan, $reader): void {
            try {
                $reader->read($scan);
            } catch (MetaApiException $exception) {
                if ($exception->isExpiredLogin()) {
                    $scan->channelConnection->markLoginExpired($exception->getMessage());
                }

                $this->fail($scan, $exception->isExpiredLogin()
                    ? __('The login to this account expired. Reconnect it in Connected accounts.')
                    : __('Instagram or Facebook did not answer. Try again in a minute.'));
            } catch (Throwable $exception) {
                report($exception);
                Log::warning('Reading posts for products failed', ['scan' => $scan->id, 'error' => $exception->getMessage()]);

                $this->fail($scan, __('Something went wrong while reading your posts. Try again.'));
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        $this->scan()?->forceFill([
            'status' => PostProductScan::FAILED,
            'error' => __('Something went wrong while reading your posts. Try again.'),
        ])->save();
    }

    private function fail(PostProductScan $scan, string $message): void
    {
        $scan->forceFill(['status' => PostProductScan::FAILED, 'error' => $message])->save();
    }

    private function scan(): ?PostProductScan
    {
        return PostProductScan::withoutGlobalScope(ShopScope::class)->find($this->scanId);
    }
}
