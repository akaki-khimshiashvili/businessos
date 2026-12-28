<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveCommentTemplateRequest;
use App\Models\ChannelConnection;
use App\Models\CommentTemplate;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Comments\CommentReplies;
use App\Services\Comments\CommentTemplateText;
use App\Services\Comments\ReadyCommentTemplates;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Comment replies" of an online shop: the switch, the owner's ready answers to comments under posts, and trying them out.
 */
class CommentReplyController extends Controller
{
    /** A shop needs few; this only stops a runaway. */
    private const MAX_TEMPLATES = 30;

    public function __construct(private CurrentShop $currentShop, private CommentTemplateText $text) {}

    public function show(ReadyCommentTemplates $ready): Response
    {
        $shop = $this->shop();

        // The first visit: the ready answers for what this shop sells.
        if (! isset($shop->settings['comment_replies']) && CommentTemplate::query()->doesntExist()) {
            $ready->addMissing($shop);
        }

        $settings = $shop->commentReplies();
        $titles = CommentTemplate::query()->pluck('title')->all();

        return Inertia::render('Settings/CommentReplies', [
            'settings' => ['on' => $settings['on'], 'greeting' => $settings['greeting'], 'public' => $settings['public'], 'ai' => $settings['ai']],
            'aiReplies' => $shop->aiRepliesEnabled(),
            'hasConnections' => ChannelConnection::query()->exists(),
            'templates' => CommentTemplate::query()->orderBy('position')->orderBy('id')->get()->map(fn (CommentTemplate $template): array => [
                'id' => $template->id,
                'title' => $template->title,
                'examples' => $template->topic?->examples($shop->type()) ?? [],
                'recognised' => $template->topic !== null,
                'keywords' => $template->keywords,
                'body' => $template->body,
                'isEnabled' => $template->is_enabled,
            ]),
            'hasMoreReady' => array_any($ready->for($shop), fn (array $template): bool => ! in_array($template['title'], $titles, true)),
            'details' => $this->details($shop),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $shop = $this->shop();
        $changes = $request->validate([
            'on' => ['sometimes', 'required', 'boolean'],
            'ai' => ['sometimes', 'required', 'boolean'],
            'greeting' => ['sometimes', 'nullable', 'string', 'max:200', $this->onlyName(...)],
            'public' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        $saved = (array) ($shop->settings['comment_replies'] ?? []);

        foreach (['greeting', 'public'] as $field) {
            if (array_key_exists($field, $changes)) {
                $changes[$field] = trim((string) $changes[$field]);
            }
        }

        foreach (['on', 'ai'] as $field) {
            if (array_key_exists($field, $changes)) {
                $changes[$field] = (bool) $changes[$field];
            }
        }

        // Only comments written from now on are answered.
        if (($changes['on'] ?? false) && ! ($saved['on'] ?? false)) {
            $changes['since'] = now()->toIso8601String();
        }

        $shop->update(['settings' => [...($shop->settings ?? []), 'comment_replies' => [...$saved, ...$changes]]]);
        Inertia::flash('success', match (true) {
            ! array_key_exists('on', $changes) => __('Saved.'),
            $changes['on'] => __('New comments are now answered in direct messages.'),
            default => __('Comment replies are off. Your team answers comments.'),
        });

        return back();
    }

    public function store(SaveCommentTemplateRequest $request): RedirectResponse
    {
        $this->shop();
        abort_if(CommentTemplate::query()->count() >= self::MAX_TEMPLATES, 422);

        CommentTemplate::query()->create([...$request->cleaned(), 'topic' => null, 'position' => (int) CommentTemplate::query()->max('position') + 1]);
        Inertia::flash('success', __('Reply saved.'));

        return back();
    }

    public function addReady(ReadyCommentTemplates $ready): RedirectResponse
    {
        $ready->addMissing($this->shop());
        Inertia::flash('success', __('Reply saved.'));

        return back();
    }

    public function updateTemplate(SaveCommentTemplateRequest $request, CommentTemplate $commentTemplate): RedirectResponse
    {
        $this->shop();
        $commentTemplate->update($request->cleaned());
        Inertia::flash('success', __('Reply saved.'));

        return back();
    }

    public function destroy(CommentTemplate $commentTemplate): RedirectResponse
    {
        $shop = $this->shop();
        $commentTemplate->delete();

        // From now on the list is the owner's own, also when they delete everything in it.
        if (! isset($shop->settings['comment_replies'])) {
            $shop->update(['settings' => [...($shop->settings ?? []), 'comment_replies' => ['on' => false]]]);
        }

        Inertia::flash('success', __('Reply deleted.'));

        return back();
    }

    /**
     * What a comment would get, without sending anything.
     */
    public function try(Request $request, CommentReplies $replies): JsonResponse
    {
        $shop = $this->shop();
        $comment = trim((string) $request->validate(['comment' => ['required', 'string', 'max:500']])['comment']);
        $product = $this->sample();
        $answer = $replies->answer($shop, $comment, $product !== null ? [$product->id] : [], null);

        return response()->json([
            'kind' => $answer->kind ?? 'team',
            'text' => $answer?->text,
            'titles' => $answer->titles ?? [],
        ]);
    }

    /**
     * What can be put in a message, by the name shown to this owner, with an example from their own shop.
     *
     * @return list<array{name: string, other: string, example: string|null}>
     */
    private function details(Shop $shop): array
    {
        $georgian = app()->getLocale() === 'ka';
        $values = $this->text->values($shop, $this->sample(), $georgian ? 'ნინო' : 'Nino');

        return array_map(
            fn (string $key, string $name): array => ['name' => $georgian ? $name : $key, 'other' => $georgian ? $key : $name, 'example' => $values[$key]],
            array_keys(CommentTemplateText::DETAILS),
            array_values(CommentTemplateText::DETAILS),
        );
    }

    private function sample(): ?Product
    {
        return Product::query()->with('variants')->where('is_active', true)->where('sell_price', '>', 0)
            ->orderByRaw("case when description is null or description = '' then 1 else 0 end")->orderBy('id')->first();
    }

    private function onlyName(string $attribute, mixed $value, Closure $fail): void
    {
        if (CommentTemplateText::unknown((string) $value) !== [] || CommentTemplateText::needsProduct((string) $value)) {
            $fail(__('The greeting can only use the buyer’s name.'));
        }
    }

    private function shop(): Shop
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        return $shop;
    }
}
