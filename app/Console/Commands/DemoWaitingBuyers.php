<?php

namespace App\Console\Commands;

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Services\Catalog\StockRequests;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts sample buyers on a shop's "Waiting for restock" page, in every state it can show: still sold out, back and ready
 * to message, back but only reachable by phone, and already told.
 *
 * Product stock is never touched (it may be synced with Shopify): "back" buyers are put on sizes that are in stock.
 * Their chats are on a demo connection, so nothing is ever sent to Meta. --fresh removes what this command made: chats
 * with external_thread_id "demo-waiting:N" (their waiting entries go with them) and the demo connection.
 */
#[Signature('demo:waiting {shop : The shop id} {--fresh : Remove the sample buyers made before first}')]
#[Description('Put sample buyers on the "Waiting for restock" page of a shop')]
class DemoWaitingBuyers extends Command
{
    private const MARKER = 'demo-waiting';

    /** How many buyers wait for each sold-out product, most wanted first. */
    private const CROWDS = [6, 4, 2, 1];

    private const BUYERS = ['ნინო ბერიძე', 'მარიამ კაპანაძე', 'ანა გელაშვილი', 'თამარ ლომიძე', 'გიორგი მაისურაძე', 'ელენე ნოზაძე', 'ლუკა ჯავახიშვილი', 'სალომე წიკლაური', 'ნათია ქავთარაძე', 'დავით ცერცვაძე', 'ქეთევან მამულაშვილი', 'ნიკა ხარაიშვილი', 'თეონა გელაშვილი', 'ეკა ბერიძე', 'ირაკლი ლომიძე', 'მაკა კაპანაძე'];

    private int $made = 0;

    public function handle(): int
    {
        $shop = Shop::query()->find((int) $this->argument('shop'));

        if ($shop === null) {
            $this->components->error('There is no shop with that id.');

            return self::FAILURE;
        }

        return app(CurrentShop::class)->runAs($shop, function () use ($shop): int {
            if ($this->option('fresh')) {
                $this->removeSamples($shop);
            } elseif (ChatConversation::query()->where('external_thread_id', 'like', self::MARKER.':%')->exists()) {
                $this->components->error('This shop already has sample buyers. Run again with --fresh to replace them.');

                return self::FAILURE;
            }

            $products = Product::query()->where('is_active', true)->with('variants')->orderByRaw('image_path is null')->orderBy('id')->get();
            $soldOut = $products->filter(fn (Product $product): bool => $product->variants->contains(fn (ProductVariant $variant): bool => $variant->stock_qty <= 0))
                ->take(count(self::CROWDS))
                ->values();
            $back = $products->whereNotIn('id', $soldOut->pluck('id'))
                ->first(fn (Product $product): bool => $product->variants->contains(fn (ProductVariant $variant): bool => $variant->stock_qty > 0));

            if ($soldOut->isEmpty() && $back === null) {
                $this->components->error('The shop needs active products with sizes or colors first.');

                return self::FAILURE;
            }

            DB::transaction(function () use ($shop, $soldOut, $back): void {
                $connection = ChannelConnection::query()->firstOrCreate(
                    ['provider' => ChannelProvider::Instagram->value, 'external_id' => self::MARKER.'-ig-'.$shop->id],
                    ['shop_id' => $shop->id, 'name' => $shop->name, 'username' => 'demo.waiting', 'status' => ChannelConnection::STATUS_ACTIVE, 'is_demo' => true],
                );

                foreach ($soldOut as $index => $product) {
                    $this->addBuyers($shop, $connection, $product->variants->where('stock_qty', '<=', 0)->values(), array_fill(0, self::CROWDS[$index], 'waiting'));
                }

                if ($back !== null) {
                    $this->addBuyers($shop, $connection, $back->variants->where('stock_qty', '>', 0)->values(), ['send', 'call', 'told', 'told']);
                }
            });

            $this->components->info("Put {$this->made} sample buyers on the waiting list of {$shop->name}.");

            return self::SUCCESS;
        });
    }

    /**
     * One buyer, with their chat, per state; they take turns asking for the given sizes.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @param  list<'waiting'|'send'|'call'|'told'>  $states
     */
    private function addBuyers(Shop $shop, ChannelConnection $connection, Collection $variants, array $states): void
    {
        foreach ($states as $index => $state) {
            $variant = $variants[$index % $variants->count()]->loadMissing('product');
            $name = self::BUYERS[$this->made % count(self::BUYERS)];
            $number = ++$this->made;
            // Meta lets a person answer within 7 days of the buyer's last message: after that, only a call.
            $askedAt = match ($state) {
                'call' => now()->subDays(11),
                'send', 'told' => now()->subDays(3),
                default => now()->subHours(5 * $number),
            };
            $details = implode(', ', array_filter([$variant->size, $variant->color]));
            $text = 'გამარჯობა! '.($details === '' ? 'ეს' : $details).' გაქვთ?';
            $messages = [['author' => $name, 'fromShop' => false, 'text' => $text, 'time' => null, 'at' => $askedAt->toIso8601String()]];

            if ($state === 'told') {
                $item = $variant->product->name.($details === '' ? '' : " ({$details})");
                $messages[] = ['author' => $shop->name, 'fromShop' => true, 'byAssistant' => true, 'assistantTag' => StockRequests::TAG, 'text' => __('Good news! :item is back in stock 🎉 Would you like to order it? Reply here and we will set it aside for you.', ['item' => $item], 'ka'), 'time' => null, 'at' => now()->subMinutes(50)->toIso8601String()];
            }

            $chat = ChatConversation::withoutEvents(fn (): ChatConversation => ChatConversation::query()->create([
                'shop_id' => $shop->id,
                'channel_connection_id' => $connection->id,
                'external_thread_id' => self::MARKER.':'.$number,
                'channel' => OrderChannel::Instagram,
                'status' => ChatStatus::Open,
                'handler' => $state === 'told' ? ChatConversation::HANDLER_AI : ChatConversation::HANDLER_PERSON,
                'intent' => ChatIntent::Stock,
                'tags' => [],
                'confidence' => 85,
                'analyzer' => 'simulated',
                'buyer_name' => $name,
                'language' => 'ka',
                'transcript' => "{$name}: {$text}",
                'messages' => $messages,
                'extracted' => ['phone' => '+9955550000'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), 'city' => null, 'address' => null, 'items' => []],
                'last_message_at' => $askedAt,
                'last_buyer_message_at' => $askedAt,
                'request_started_at' => $askedAt,
            ]));

            $isBack = $state !== 'waiting';

            (new StockRequest)->forceFill([
                'shop_id' => $shop->id,
                'product_id' => $variant->product_id,
                'product_variant_id' => $variant->id,
                'chat_conversation_id' => $chat->id,
                'wants_reminder' => $number % 3 === 0 ? true : null,
                'restocked_at' => $isBack ? now()->subHour() : null,
                // Already "handled", so the scheduled round sends these buyers nothing.
                'checked_at' => $isBack ? now()->subHour() : null,
                'told_at' => $state === 'told' ? now()->subMinutes(50) : null,
                'created_at' => $askedAt,
            ])->save();
        }
    }

    private function removeSamples(Shop $shop): void
    {
        DB::transaction(function () use ($shop): void {
            $chats = ChatConversation::query()->where('external_thread_id', 'like', self::MARKER.':%');
            StockRequest::query()->whereIn('chat_conversation_id', (clone $chats)->select('id'))->delete();
            $chats->delete();
            ChannelConnection::query()->where('external_id', self::MARKER.'-ig-'.$shop->id)->delete();
        });
    }
}
