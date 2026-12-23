<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Http\Requests\Inbox\ImportChatRequest;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\IncomingMessage;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaApiMessages;
use App\Services\Channels\MetaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * "Import a chat": pick a conversation from a connected Instagram or Facebook account and bring it in with all its
 * messages, read and sorted like any other chat. Nothing is copied by hand and nothing is sent to the buyer.
 */
class ChatImportController extends Controller
{
    /** How many recent conversations each account lists, and how many messages an import brings. */
    private const LIST_LIMIT = 25;

    private const MESSAGE_LIMIT = 50;

    public function __construct(private MetaClient $meta) {}

    /**
     * The latest conversations of every connected account, newest first, for the picker.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('create', ChatConversation::class);

        // WhatsApp keeps no conversation list to pick from: its chats come in as they are written.
        $connections = ChannelConnection::query()->where('is_demo', false)->whereNot('provider', ChannelProvider::Whatsapp)->get()->filter(fn (ChannelConnection $connection): bool => $connection->isActive());
        $chats = [];
        $failed = [];

        foreach ($connections as $connection) {
            try {
                $conversations = $this->meta->conversations($connection, self::LIST_LIMIT);
            } catch (MetaApiException $exception) {
                if ($exception->isExpiredLogin()) {
                    $connection->markLoginExpired($exception->getMessage());
                }

                $failed[] = $this->accountLabel($connection);

                continue;
            }

            $buyerIds = [];

            foreach ($conversations as $conversation) {
                $buyer = $this->buyer($connection, $conversation);

                if ($buyer === null) {
                    continue;
                }

                $last = $conversation['messages']['data'][0] ?? [];
                $text = trim((string) ($last['message'] ?? ''));
                $buyerIds[] = $buyer['id'];

                $chats[] = [
                    'key' => $connection->id.':'.$conversation['id'],
                    'connectionId' => $connection->id,
                    'conversationId' => (string) $conversation['id'],
                    'provider' => $connection->provider->value,
                    'account' => $this->accountLabel($connection),
                    'buyerId' => $buyer['id'],
                    'name' => $buyer['name'],
                    'preview' => $text !== '' ? mb_strimwidth($text, 0, 90, '…') : ($last === [] ? null : '📎'),
                    'fromShop' => (string) ($last['from']['id'] ?? '') === $connection->external_id,
                    'at' => isset($conversation['updated_time']) ? Carbon::parse((string) $conversation['updated_time'])->toIso8601String() : null,
                    'chatId' => null,
                ];
            }

            // Chats already in the app open instead of being imported again (an import still adds anything missing).
            $known = ChatConversation::query()
                ->withWords()
                ->where('channel_connection_id', $connection->id)
                ->whereIn('external_thread_id', $buyerIds)
                ->pluck('id', 'external_thread_id');

            foreach ($chats as $index => $chat) {
                if ($chat['connectionId'] === $connection->id && isset($known[$chat['buyerId']])) {
                    $chats[$index]['chatId'] = $known[$chat['buyerId']];
                }
            }
        }

        usort($chats, fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));

        return response()->json([
            'chats' => array_map(fn (array $chat): array => array_diff_key($chat, ['buyerId' => true]), $chats),
            'failed' => $failed,
            'hasConnections' => $connections->isNotEmpty(),
        ]);
    }

    /**
     * Bring the picked conversation in: its latest messages, then read once (topic, items, phone, address, customer).
     */
    public function store(ImportChatRequest $request, MetaApiMessages $apiMessages, ChannelMessageIngestor $ingestor): RedirectResponse
    {
        $connection = ChannelConnection::query()->where('is_demo', false)->whereNot('provider', ChannelProvider::Whatsapp)->findOrFail($request->integer('connection_id'));

        try {
            $raw = $this->meta->conversationMessages($connection, $request->string('conversation_id')->toString(), self::MESSAGE_LIMIT);
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            return back()->withErrors(['conversation_id' => __('Could not read this chat from :account. Try again in a moment.', ['account' => $this->accountLabel($connection)])]);
        }

        $messages = array_values(array_filter(array_map(fn (array $message): ?IncomingMessage => $apiMessages->toIncoming($connection, $message), $raw)));
        $conversation = $ingestor->importThread($connection, $messages);

        if ($conversation === null) {
            return back()->withErrors(['conversation_id' => __('This chat has no messages from the buyer to read yet.')]);
        }

        if ($request->string('then')->toString() === 'order') {
            Inertia::flash('success', __('Filled in from the chat. Check everything before saving.'));

            return redirect()->route('orders.create', ['chat' => $conversation->id]);
        }

        Inertia::flash('success', __('Chat imported and sorted into “:tab”.', ['tab' => __(ucfirst($conversation->intent->section()))]));

        return redirect()->route('inbox.show', $conversation);
    }

    /**
     * Who the conversation is with (not the shop itself): their id and the name to show.
     *
     * @param  array<string, mixed>  $conversation
     * @return array{id: string, name: string}|null
     */
    private function buyer(ChannelConnection $connection, array $conversation): ?array
    {
        foreach ((array) ($conversation['participants']['data'] ?? []) as $participant) {
            $id = (string) ($participant['id'] ?? '');

            if ($id !== '' && $id !== $connection->external_id) {
                return ['id' => $id, 'name' => (string) ($participant['username'] ?? $participant['name'] ?? $id)];
            }
        }

        return null;
    }

    private function accountLabel(ChannelConnection $connection): string
    {
        return $connection->username !== null ? '@'.$connection->username : (string) $connection->name;
    }
}
