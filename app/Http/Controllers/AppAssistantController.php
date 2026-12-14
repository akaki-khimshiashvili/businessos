<?php

namespace App\Http\Controllers;

use App\Models\HelpChat;
use App\Services\Help\AppAssistant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The in-app assistant's chats. Each person reads and continues only their own.
 */
class AppAssistantController extends Controller
{
    /** How much of a chat goes to the assistant with each question. */
    private const HISTORY = 12;

    /** The chats listed as history. */
    private const LISTED = 30;

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'chats' => $this->own($request)->latest('updated_at')->latest('id')->limit(self::LISTED)->get()->map(fn (HelpChat $chat): array => [
                'id' => $chat->id,
                'title' => $chat->title,
                'at' => $chat->updated_at->locale(app()->getLocale())->translatedFormat('j F, H:i'),
            ]),
        ]);
    }

    public function show(Request $request, int $chat): JsonResponse
    {
        $record = $this->own($request)->findOrFail($chat);

        return response()->json(['id' => $record->id, 'messages' => $record->messages]);
    }

    /**
     * Asks the next question, in the given chat or a new one. Nothing is saved when the assistant cannot answer.
     */
    public function store(Request $request, AppAssistant $assistant): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'chat' => ['nullable', 'integer'],
            'page' => ['nullable', 'string', 'max:200', 'regex:/^\/[A-Za-z0-9\/_-]*$/'],
        ]);

        $chat = isset($data['chat']) ? $this->own($request)->findOrFail($data['chat']) : null;
        $messages = [...($chat === null ? [] : $chat->messages), ['role' => 'user', 'text' => $data['message']]];

        $recent = array_slice($messages, -self::HISTORY);

        // What is sent starts with the person's own message.
        while ($recent !== [] && $recent[0]['role'] !== 'user') {
            array_shift($recent);
        }

        $answer = $assistant->reply(array_map(fn (array $message): array => ['role' => $message['role'], 'text' => $message['text']], $recent), $data['page'] ?? null);

        if ($answer === null) {
            return response()->json(['chat' => $chat?->id, 'reply' => null, 'support' => null]);
        }

        $messages[] = ['role' => 'assistant', 'text' => $answer['reply'], 'support' => $answer['support']];

        if ($chat === null) {
            $chat = HelpChat::query()->create(['user_id' => $request->user()?->id, 'title' => Str::limit(Str::squish($data['message']), 110), 'messages' => $messages]);
        } else {
            $chat->update(['messages' => $messages]);
        }

        return response()->json(['chat' => $chat->id, ...$answer]);
    }

    /**
     * Remembers that the support request offered in a message was sent, so it is not offered twice.
     */
    public function sent(Request $request, int $chat): JsonResponse
    {
        $index = $request->validate(['index' => ['required', 'integer', 'min:0']])['index'];
        $record = $this->own($request)->findOrFail($chat);
        $messages = $record->messages;

        abort_unless(isset($messages[$index]['support']), 422);

        $messages[$index]['sent'] = true;
        $record->update(['messages' => $messages]);

        return response()->json(['id' => $record->id]);
    }

    public function destroy(Request $request, int $chat): JsonResponse
    {
        $this->own($request)->findOrFail($chat)->delete();

        return response()->json(['id' => $chat]);
    }

    /**
     * @return Builder<HelpChat>
     */
    private function own(Request $request): Builder
    {
        return HelpChat::query()->where('user_id', $request->user()?->id);
    }
}
