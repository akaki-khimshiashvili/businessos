<?php

namespace App\Http\Controllers;

use App\Enums\HandoffReason;
use App\Models\Shop;
use App\Services\Assistant\TestBot;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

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
                'photos' => $message['photos'] ?? [],
                'debug' => isset($message['debug']) ? $this->debug($message['debug']) : null,
            ], $this->bot->messages($shop, $request->user())),
            'left' => $this->bot->left($shop),
            'limit' => $this->bot->dailyLimit(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $shop = $this->shop();
        $validated = $request->validate(['text' => ['required', 'string', 'max:1000']]);

        try {
            $sent = $this->bot->send($shop, $request->user(), trim($validated['text']));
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
     * @return array{seconds: float, usedAi: bool, handoff: string|null, order: array{items: list<string>, phone: string|null, city: string|null, address: string|null}|null}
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
