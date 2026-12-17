<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Enums\HandoffReason;
use App\Models\ChannelConnection;
use App\Models\Shop;
use App\Services\Assistant\TestBot;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Test your assistant": the owner writes as a buyer and sees what the AI assistant would answer (see TestBot).
 */
class TestBotController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private TestBot $bot) {}

    public function show(Request $request): Response
    {
        $shop = $this->shop();

        return Inertia::render('Settings/AiTest', [
            'messages' => array_map(fn (array $message): array => [
                'fromShop' => $message['fromShop'],
                'text' => $message['text'],
                'photos' => [
                    ...($message['photos'] ?? []),
                    ...array_map(fn (string $file): string => route('settings.ai.test.photo', ['file' => $file], absolute: false), $message['files'] ?? []),
                ],
                'post' => ($message['context']['kind'] ?? null) === 'post_share' ? ['caption' => $message['context']['caption'] ?? null] : null,
                'debug' => isset($message['debug']) ? $this->debug($message['debug']) : null,
            ], $this->bot->messages($shop, $request->user())),
            'left' => $this->bot->left($shop),
            'limit' => $this->bot->dailyLimit(),
            'accounts' => $shop->type()->value === 'clinic' ? [] : ChannelConnection::query()
                ->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp)->orderByDesc('provider')->get()
                ->map(fn (ChannelConnection $connection): array => [
                    'id' => $connection->id,
                    'provider' => $connection->provider->value,
                    'name' => $connection->provider === ChannelProvider::Instagram && $connection->username ? '@'.ltrim($connection->username, '@') : $connection->name,
                ])->all(),
        ]);
    }

    /**
     * A picture from the owner's own test chat.
     */
    public function photo(Request $request, string $file): StreamedResponse
    {
        $path = $this->bot->file($this->shop(), $request->user(), $file);

        abort_if($path === null, 404);

        return Storage::disk(config('filesystems.default'))->response($path, 'photo.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=1800',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $shop = $this->shop();
        $validated = $request->validate([
            'text' => ['required_without_all:photos,post', 'nullable', 'string', 'max:1000'],
            'photos' => ['sometimes', 'array', 'max:3', 'prohibits:post'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=8000,max_height=8000'],
            'post' => ['sometimes', 'string', 'max:100'],
            'account' => ['required_with:post', 'integer'],
        ]);
        $post = isset($validated['post']) ? [
            'connection' => ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp)->findOrFail($validated['account']),
            'id' => $validated['post'],
        ] : null;

        try {
            $sent = $this->bot->send($shop, $request->user(), trim((string) ($validated['text'] ?? '')), array_values($request->file('photos', [])), $post);
        } catch (\Throwable $exception) {
            report($exception);
            Inertia::flash('error', __('The assistant could not answer just now. Please try again.'));

            return back();
        }

        if (! $sent) {
            Inertia::flash('error', __('That was today’s last test message. You can test again tomorrow.'));
        }

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->bot->reset($this->shop(), $request->user());

        return back();
    }

    /**
     * What happened behind one answer, in the owner's words.
     *
     * @param  array<string, mixed>  $debug
     * @return array{seconds: float, usedAi: bool, handoff: string|null, recognised: array{products: list<string>, seen: string|null}|null, order: array{items: list<string>, phone: string|null, city: string|null, address: string|null}|null}
     */
    private function debug(array $debug): array
    {
        $order = is_array($debug['order'] ?? null) ? $debug['order'] : null;
        $items = array_map(
            fn (array $item): string => implode(' · ', array_filter([$item['name'], $item['size'], $item['color'], $item['quantity'] > 1 ? '×'.$item['quantity'] : null])),
            $order['items'] ?? [],
        );
        $hasOrder = $order !== null && ($items !== [] || array_filter([$order['phone'], $order['city'], $order['address']]) !== []);
        $handoff = HandoffReason::tryFrom((string) ($debug['handoff'] ?? ''));

        return [
            'seconds' => (float) ($debug['seconds'] ?? 0),
            'usedAi' => (bool) ($debug['usedAi'] ?? false),
            'handoff' => $handoff !== null ? __($handoff->label()) : null,
            'recognised' => ($debug['attached'] ?? false) ? ['products' => $debug['products'] ?? [], 'seen' => $debug['seen'] ?? null] : null,
            'order' => $hasOrder ? ['items' => $items, 'phone' => $order['phone'], 'city' => $order['city'], 'address' => $order['address']] : null,
        ];
    }

    private function shop(): Shop
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        return $shop;
    }
}
