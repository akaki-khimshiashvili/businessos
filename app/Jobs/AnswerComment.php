<?php

namespace App\Jobs;

use App\Enums\HandoffReason;
use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Notifications\NewChatNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\AssistantMessage;
use App\Services\Assistant\ChatAssistant;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Services\Chat\LeadScoring;
use App\Services\Comments\CommentAnswer;
use App\Services\Comments\CommentReplies;
use App\Support\Redactor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Answers a comment under a post with a direct message (see CommentReplies). Meta allows one per comment, so it is never
 * retried; when nothing could be sent, the team hears about the comment as if there were no automatic answers.
 */
class AnswerComment implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function __construct(public int $conversationId, public bool $tellTeam) {}

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    public function handle(CurrentShop $currentShop, CommentReplies $replies, ChatAssistant $assistant, ChannelReplySender $sender, AssistantAllowance $allowance): void
    {
        $conversation = ChatConversation::withoutGlobalScope(ShopScope::class)->find($this->conversationId);
        $shop = $conversation !== null ? Shop::query()->find($conversation->shop_id) : null;

        if ($conversation === null || $shop === null) {
            return;
        }

        $currentShop->runAs($shop, fn () => Cache::lock('answer-comment:'.$conversation->id, 90)->get(function () use ($conversation, $shop, $replies, $assistant, $sender, $allowance): void {
            $conversation->refresh();

            // Answered meanwhile: by someone from the team, or together with an earlier comment.
            if ($conversation->answerableComment() === null) {
                return;
            }

            if (! $this->answer($conversation, $shop, $replies, $assistant, $sender, $allowance) && $this->tellTeam) {
                $comment = collect($conversation->messages)->last(fn (array $message): bool => ! $message['fromShop'] && ($message['comment'] ?? false) === true);
                Notification::send($shop->recipients(), new NewChatNotification($conversation, Str::limit($comment['text'] ?? '', 120), $comment));
            }
        }));
    }

    private function answer(ChatConversation $conversation, Shop $shop, CommentReplies $replies, ChatAssistant $assistant, ChannelReplySender $sender, AssistantAllowance $allowance): bool
    {
        $answer = $replies->answerTo($conversation, $shop);

        if ($answer === null) {
            return false;
        }

        $byAi = $answer->kind === CommentAnswer::AI;
        $text = $byAi ? $this->written($conversation, $shop, $assistant) : $answer->text;

        if ($text === null || $text === '') {
            return false;
        }

        // Writing takes the assistant a while: someone may have answered meanwhile.
        $conversation->refresh()->load('channelConnection');

        if ($conversation->answerableComment() === null || $conversation->personWroteRecently() || $conversation->isBlockedFromAi()) {
            return true;
        }

        $replies->remember($conversation, $answer);

        try {
            $sender->send($conversation, $text, sender: null, byAssistant: true, assistantTag: $byAi ? null : CommentReplies::TAG, publicReply: $shop->commentReplies()['public']);
        } catch (MetaApiException $exception) {
            Log::warning('Comment could not be answered', ['conversation' => $conversation->id, 'error' => Redactor::scrub($exception->getMessage())]);

            return false;
        }

        if ($byAi) {
            $allowance->record($conversation, $shop);
        }

        // Answered: it no longer waits for the team, and what they write back is the assistant's.
        $conversation->refresh();

        if ($conversation->handoff_reason === HandoffReason::Comment) {
            $conversation->handBackToAi();
            $conversation->save();
        }

        return true;
    }

    /**
     * The assistant's own answer; null when it would rather leave the comment to a person.
     */
    private function written(ChatConversation $conversation, Shop $shop, ChatAssistant $assistant): ?string
    {
        $decision = $assistant->decide($conversation);

        if ($decision->lead !== null) {
            app(LeadScoring::class)->fromAssistant($conversation, $decision->lead, notify: false);
        }

        return $decision->reply === null || $decision->handoff !== null
            ? null
            : app(AssistantMessage::class)->compose($conversation, $shop, new AssistantDecision($decision->reply, language: $decision->language));
    }
}
