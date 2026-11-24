<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PicksDemoShop;
use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\IncomingMessage;
use App\Services\Chat\SampleChats;
use App\Services\Chat\TranscriptParser;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Signature('channels:simulate
    {shop? : Shop id (defaults to the shop of whoever used the app last)}
    {--provider=instagram : instagram or facebook}
    {--from= : Buyer name or Instagram handle; the same name continues the same thread}
    {--text= : What the buyer writes}
    {--reply : The message comes from the shop instead (as if answered in the Instagram/Messenger app)}
    {--photo= : Attach a photo: a file path, or product:ID to send that product\'s own photo}
    {--story : The message is a reply to a story (the photo, if any, is the story)}
    {--comment : The message is a comment under a post instead of a direct message}
    {--caption= : Caption of the post the comment is under, e.g. the product name}
    {--sample= : Play a sample chat instead, e.g. order, size, price}')]
#[Description('Demo without a Meta app: a message arrives on a demo Instagram/Facebook account exactly as a real webhook would deliver it')]
class SimulateChannelMessage extends Command
{
    use PicksDemoShop;

    public function handle(ChannelMessageIngestor $ingestor, CurrentShop $currentShop, TranscriptParser $parser): int
    {
        $shopId = $this->argument('shop');
        $shop = $this->demoShop($shopId);
        $provider = ChannelProvider::tryFrom((string) $this->option('provider'));

        if ($shop === null || $provider === null) {
            $this->components->error($shop === null ? 'No shop found.' : 'Provider must be instagram or facebook.');

            return self::FAILURE;
        }

        $connection = $this->demoConnection($shop, $provider);
        $messages = $this->messages($shop, $parser, $currentShop);

        if ($messages === null) {
            return self::FAILURE;
        }

        $photo = $this->option('photo') !== null ? $this->storePhoto($shop, (string) $this->option('photo'), $currentShop) : null;

        if ($this->option('photo') !== null && $photo === null) {
            return self::FAILURE;
        }

        foreach ($messages as [$from, $text, $fromShop]) {
            $buyer = $from ?? 'nino.b_92';
            $story = (bool) $this->option('story');
            $comment = (bool) $this->option('comment');
            $incoming = new IncomingMessage(
                provider: $provider,
                accountId: $connection->external_id,
                buyerId: 'demo-'.substr(md5(mb_strtolower($buyer)), 0, 16),
                mid: 'demo-'.Str::uuid()->toString(),
                text: $text,
                fromShop: $fromShop,
                sentAt: now(),
                attachment: $photo !== null && ! $story ? 'image' : null,
                media: $photo !== null && ! $story ? [['type' => 'image', 'url' => 'local:'.$photo]] : [],
                context: match (true) {
                    $comment => ['kind' => 'comment', 'caption' => $this->option('caption'), 'url' => $photo !== null ? 'local:'.$photo : null],
                    $story => ['kind' => 'story_reply', 'url' => $photo !== null ? 'local:'.$photo : null],
                    default => null,
                },
                commentId: $comment ? 'demo-c-'.Str::uuid()->toString() : null,
            );

            $conversation = $ingestor->ingest($incoming, ['name' => $buyer, 'username' => $provider === ChannelProvider::Instagram ? Str::slug($buyer, '.') : null]);
            $this->components->twoColumnDetail(($fromShop ? $connection->name : $buyer).': '.Str::limit($text, 60), "chat #{$conversation?->id} · {$conversation?->intent->value} · {$conversation?->status->value}");
        }

        $this->components->info("Delivered to “{$shop->name}” through the demo {$provider->value} account.");

        return self::SUCCESS;
    }

    /**
     * Puts the photo where a demo message can point to it; "product:ID" uses that product's own photo.
     */
    private function storePhoto(Shop $shop, string $photo, CurrentShop $currentShop): ?string
    {
        $disk = Storage::disk(config('filesystems.default'));

        if (str_starts_with($photo, 'product:')) {
            $product = $currentShop->runAs($shop, fn () => Product::query()->find((int) substr($photo, 8)));
            $bytes = $product?->image_path !== null && $disk->exists($product->image_path) ? (string) $disk->get($product->image_path) : null;
        } else {
            $bytes = is_file($photo) ? (string) file_get_contents($photo) : null;
        }

        if ($bytes === null || $bytes === '') {
            $this->components->error('Photo not found (or that product has no photo).');

            return null;
        }

        $path = 'simulator/'.Str::uuid()->toString().'.jpg';
        $disk->put($path, $bytes);

        return $path;
    }

    private function demoConnection(Shop $shop, ChannelProvider $provider): ChannelConnection
    {
        return ChannelConnection::withoutGlobalScope(ShopScope::class)->firstOrCreate(
            ['provider' => $provider, 'external_id' => "demo-{$provider->value}-{$shop->id}"],
            [
                'shop_id' => $shop->id,
                'name' => $shop->name,
                'username' => $provider === ChannelProvider::Instagram ? Str::slug($shop->name, '.') ?: 'demo.shop' : null,
                'status' => ChannelConnection::STATUS_ACTIVE,
                'is_demo' => true,
            ],
        );
    }

    /**
     * @return list<array{0: string|null, 1: string, 2: bool}>|null [author, text, from the shop]
     */
    private function messages(Shop $shop, TranscriptParser $parser, CurrentShop $currentShop): ?array
    {
        if ($this->option('sample') === null) {
            $text = trim((string) $this->option('text'));

            if ($text === '' && $this->option('photo') === null) {
                $this->components->error('Give --text="…", --photo=… or --sample=order|size|price|…');

                return null;
            }

            return [[$this->option('from'), $text, (bool) $this->option('reply')]];
        }

        $sample = collect(SampleChats::all())->firstWhere('key', $this->option('sample'));

        if ($sample === null) {
            $this->components->error('Unknown sample. Try one of: '.collect(SampleChats::all())->pluck('key')->implode(', '));

            return null;
        }

        $parsed = $currentShop->runAs($shop, fn (): array => $parser->parse($sample['transcript'], $shop->name));
        $buyer = $this->option('from') ?? collect($parsed)->firstWhere('fromShop', false)['author'] ?? null;

        return array_map(fn (array $message): array => [$buyer, $message['text'], $message['fromShop']], $parsed);
    }
}
