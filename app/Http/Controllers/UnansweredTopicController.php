<?php

namespace App\Http\Controllers;

use App\Http\Requests\Knowledge\SaveKnowledgeEntryRequest;
use App\Models\AssistantQuestion;
use App\Models\AssistantQuestionTopic;
use App\Models\KnowledgeEntry;
use App\Support\ShopTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What customers asked that the AI assistant could not answer, most asked first. The owner answers a topic once, as an
 * AI knowledge entry, or dismisses it. Owner only: it shows customers' own messages.
 */
class UnansweredTopicController extends Controller
{
    /** How many of a topic's messages the page shows, newest first. */
    private const EXAMPLES = 5;

    public function index(): Response
    {
        Gate::authorize('create', KnowledgeEntry::class);

        $topics = AssistantQuestionTopic::query()
            ->has('questions')
            ->withCount('questions')
            ->with(['questions' => fn ($query) => $query->latest('id')->limit(self::EXAMPLES)])
            ->orderByDesc('questions_count')
            ->latest('updated_at')
            ->get();

        return Inertia::render('Knowledge/Questions', [
            'topics' => $topics->map(fn (AssistantQuestionTopic $topic): array => [
                'id' => $topic->id,
                'title' => $topic->title,
                'count' => (int) $topic->getAttribute('questions_count'),
                'lastAsked' => ShopTime::local($topic->updated_at)->locale(app()->getLocale())->translatedFormat('j F'),
                'examples' => $topic->questions->map(fn (AssistantQuestion $question): array => [
                    'id' => $question->id,
                    'text' => $question->question,
                    'chatId' => $question->chat_conversation_id,
                    'date' => ShopTime::local($question->created_at)->locale(app()->getLocale())->translatedFormat('j F, H:i'),
                ])->all(),
            ])->all(),
            'limits' => ['title' => KnowledgeEntry::MAX_TITLE_CHARS, 'body' => KnowledgeEntry::MAX_BODY_CHARS],
        ]);
    }

    public function answer(SaveKnowledgeEntryRequest $request, AssistantQuestionTopic $topic): RedirectResponse
    {
        DB::transaction(function () use ($request, $topic): void {
            KnowledgeEntry::create($request->entryAttributes());
            $topic->delete();
        });

        Inertia::flash('success', __('Saved. The assistant uses it from its next reply.'));

        return back();
    }

    public function destroy(AssistantQuestionTopic $topic): RedirectResponse
    {
        Gate::authorize('create', KnowledgeEntry::class);

        $topic->delete();
        Inertia::flash('success', __('Removed from the list.'));

        return back();
    }
}
