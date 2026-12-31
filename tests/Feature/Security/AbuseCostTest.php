<?php

use App\Models\ChannelConnection;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Catalog\ProductPhotoReader;
use App\Services\Catalog\SpreadsheetReader;
use App\Services\Channels\IncomingMessage;
use App\Services\Channels\MessageEnricher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| What a stranger can make the platform spend: paid looks at photos, and memory on files that unpack to gigabytes.
*/

it('stops paying to look at a buyer’s unrecognised photos after thirty a day, and only theirs', function () {
    Storage::fake(config('filesystems.default'));
    [, $shop] = ownerWithShop();
    $reads = 0;
    $reader = Mockery::mock(ProductPhotoReader::class, [app(ProductPhotoMatcher::class)])->makePartial();
    $reader->shouldReceive('read')->andReturnUsing(function () use (&$reads): array {
        $reads++;

        return ['productIds' => [], 'seen' => 'A photo.', 'items' => []];
    });
    app()->instance(ProductPhotoReader::class, $reader);

    inShop($shop, function () use ($shop, &$reads): void {
        $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'is_demo' => true]);
        $path = "chat-media/{$shop->id}/photo.jpg";
        Storage::disk(config('filesystems.default'))->put($path, UploadedFile::fake()->image('photo.jpg', 40, 40)->getContent());
        $send = fn (string $buyer, int $number): array => app(MessageEnricher::class)->enrich($connection, new IncomingMessage($connection->provider, $connection->external_id, $buyer, "mid-{$buyer}-{$number}", '', false, now(), 'image', [['type' => 'image', 'url' => 'local:'.$path]]));

        foreach (range(1, 32) as $number) {
            $last = $send('buyer-1', $number);
        }

        expect($reads)->toBe(30)->and($last['seen'])->toBeNull()->and($last['media'])->toHaveCount(1);

        $send('buyer-2', 1);
        expect($reads)->toBe(31);
    });
});

it('refuses a spreadsheet that unpacks to gigabytes', function () {
    $path = tempnam(sys_get_temp_dir(), 'bomb');
    $part = str_repeat("\0", 50 * 1024 * 1024);
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach (range(1, 7) as $number) {
        $zip->addFromString("xl/worksheets/sheet{$number}.xml", $part);
    }

    $zip->close();

    try {
        expect(filesize($path))->toBeLessThan(10 * 1024 * 1024)
            ->and(fn () => app(SpreadsheetReader::class)->preview($path, 'xlsx'))->toThrow(RuntimeException::class, 'too large');
    } finally {
        unlink($path);
    }
});
