<?php

namespace App\Services\Chat;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Services\Health\Alerter;
use Illuminate\Support\Facades\Log;

/**
 * Splits a pasted chat that has no "Name: text" lines (a chat selected and copied from Instagram, Messenger or
 * WhatsApp Web) into messages, using Claude.
 *
 * Claude only says which numbered lines form each message and who wrote it; the text itself is always taken from the
 * paste, so nothing can be reworded or made up. Lines it leaves out are the app's own labels (timestamps, "Seen",
 * "You sent", the buyer's name above their messages). Returns null when Claude is not set up or cannot answer, so the
 * caller falls back to the rules.
 */
class AiTranscriptSplitter
{
    /** Longer pastes are left to the rules: one call should stay quick and cheap. */
    private const MAX_LINES = 400;

    public function __construct(private Client $client) {}

    public function isAvailable(): bool
    {
        return filled(config('services.anthropic.api_key'));
    }

    /**
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null}>|null
     */
    public function split(string $transcript, ?string $shopName = null): ?array
    {
        $lines = array_values(array_filter(
            array_map(trim(...), preg_split('/\R/u', trim($transcript)) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        if (! $this->isAvailable() || $lines === [] || count($lines) > self::MAX_LINES) {
            return null;
        }

        try {
            $answer = $this->ask($lines, $shopName);
        } catch (AnthropicException $exception) {
            app(Alerter::class)->raise('ai.unavailable', 'error', 'Claude is not answering: pasted chats are split by the simpler rules',
                $exception->getMessage()."\nCheck the Anthropic status page, the API key and the account's credit.", remindAfterMinutes: 120);

            return null;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        return $answer === null ? null : $this->messages($answer, $lines, $shopName);
    }

    /**
     * @param  list<string>  $lines
     * @return array{buyer: string|null, messages: list<array{from: string, first: int, last: int, time: string|null}>}|null
     *
     * @throws AnthropicException
     */
    private function ask(array $lines, ?string $shopName): ?array
    {
        $numbered = implode("\n", array_map(fn (string $line, int $index): string => ($index + 1).'| '.$line, $lines, array_keys($lines)));

        $response = $this->client->messages->create(
            maxTokens: 4096,
            messages: [['role' => 'user', 'content' => "<chat>\n{$numbered}\n</chat>"]],
            model: (string) config('businessos.assistant.model'),
            system: [['type' => 'text', 'text' => $this->instructions($shopName), 'cacheControl' => ['type' => 'ephemeral']]],
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $this->schema())),
        );

        Log::debug('Claude chat split', [
            'lines' => count($lines),
            'input' => $response->usage->inputTokens,
            'output' => $response->usage->outputTokens,
        ]);

        if ($response->stopReason !== 'end_turn') {
            return null;
        }

        $text = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        $answer = json_decode($text, true);

        return is_array($answer) && is_array($answer['messages'] ?? null) ? $answer : null;
    }

    /**
     * Turns Claude's line ranges back into messages built from the pasted lines. Ranges that are out of bounds, out of
     * order or overlap an earlier one are skipped.
     *
     * @param  array{buyer?: mixed, messages: list<mixed>}  $answer
     * @param  list<string>  $lines
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null}>|null
     */
    private function messages(array $answer, array $lines, ?string $shopName): ?array
    {
        $buyer = is_string($answer['buyer'] ?? null) && trim($answer['buyer']) !== '' ? mb_substr(trim($answer['buyer']), 0, 60) : null;
        $messages = [];
        $nextLine = 1;

        foreach ($answer['messages'] as $range) {
            $first = $range['first'] ?? null;
            $last = $range['last'] ?? null;

            if (! is_int($first) || ! is_int($last) || $first < $nextLine || $last < $first || $last > count($lines)) {
                continue;
            }

            $fromShop = ($range['from'] ?? null) === 'shop';
            $time = is_string($range['time'] ?? null) && preg_match('/^\d{1,2}:\d{2}$/', $range['time']) ? $range['time'] : null;

            $messages[] = [
                'author' => $fromShop ? $shopName : $buyer,
                'fromShop' => $fromShop,
                'text' => implode("\n", array_slice($lines, $first - 1, $last - $first + 1)),
                'time' => $time,
            ];
            $nextLine = $last + 1;
        }

        return $messages === [] ? null : $messages;
    }

    private function instructions(?string $shopName): string
    {
        $shop = $shopName !== null ? " The shop is called \"{$shopName}\"." : '';

        return <<<TXT
            You read a chat between a shop and a buyer that the shop's owner selected and copied from Instagram, Facebook Messenger or WhatsApp Web and pasted as plain text.{$shop} Lines are numbered.

            Split it into messages, in order:
            - A message is one or more consecutive lines written by the same person in one go. Usually each line is its own message; join lines only when they are clearly one message broken over several lines.
            - "from" is "shop" for the shop's side and "buyer" for the customer. Clues: lines after "You sent", "You:", "შენ", "თქვენ" or the shop's name are the shop's; lines after the buyer's name or handle, or "<name> sent", are the buyer's. The shop answers questions, gives prices, sizes, stock, delivery and payment details; the buyer asks, chooses and sends their phone and address. The buyer usually writes first.
            - Leave out lines that are part of the app, not something someone wrote: dates and times, "Seen", "Delivered", "Active now", "Reply", "Replied to you", "You sent", "<name> sent", "Liked a message", reactions, "Enter", the names or handles shown above messages, and the chat header. Leaving a line out is the only way to drop it.
            - "time" is the time (HH:MM, 24-hour) shown next to the message if there is one, else null.
            - "buyer" is the buyer's name or handle if the chat shows it, else null.

            "first" and "last" are line numbers (both included). Ranges go in order and never overlap. Never invent lines.
            TXT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'buyer' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                'messages' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'from' => ['type' => 'string', 'enum' => ['buyer', 'shop']],
                            'first' => ['type' => 'integer'],
                            'last' => ['type' => 'integer'],
                            'time' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                        ],
                        'required' => ['from', 'first', 'last', 'time'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['buyer', 'messages'],
            'additionalProperties' => false,
        ];
    }
}
