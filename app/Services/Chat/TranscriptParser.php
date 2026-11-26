<?php

namespace App\Services\Chat;

/**
 * Splits a pasted chat into messages and works out which side is the shop.
 *
 * Understands WhatsApp exports ("[21/11/2026, 14:02] Nino: …" and "21/11/2026, 14:02 - Nino: …"), WhatsApp Web
 * copies ("[14:02, 21/11/2026] Nino: …"), plain "Name: text" lines, and text with no names at all (then each line is
 * its own message, all treated as the buyer's). Lines without a speaker continue the previous message.
 */
class TranscriptParser
{
    /** Labels sellers use for themselves when they type or copy a chat. */
    private const SHOP_LABELS = ['me', 'you', 'shop', 'seller', 'მე', 'შენ', 'თქვენ', 'მაღაზია', 'გამყიდველი', 'ჩვენ'];

    /**
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null}>
     */
    public function parse(string $transcript, ?string $shopName = null): array
    {
        $lines = array_map($this->splitLine(...), array_values(array_filter(
            array_map(trim(...), preg_split('/\R/u', trim($transcript)) ?: []),
            fn (string $line): bool => $line !== '',
        )));
        $hasNames = array_filter($lines, fn (array $line): bool => $line[1] !== null) !== [];
        $messages = [];

        foreach ($lines as [$time, $author, $text]) {
            // With no names anywhere, nothing says two lines belong together: keep each one as its own message.
            if ($author === null && $messages !== [] && $hasNames) {
                $messages[array_key_last($messages)]['text'] .= "\n".$text;

                continue;
            }

            $messages[] = ['author' => $author, 'fromShop' => false, 'text' => $text, 'time' => $time];
        }

        return $this->markShopSide($messages, $shopName);
    }

    /**
     * Whether every message has a named speaker, so the shop's side could be worked out without guessing.
     *
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $messages
     */
    public function namesEverySpeaker(array $messages): bool
    {
        return $messages !== [] && array_filter($messages, fn (array $message): bool => $message['author'] === null) === [];
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string}
     */
    private function splitLine(string $line): array
    {
        $time = null;

        // WhatsApp: "[21/11/2026, 14:02] " or "21/11/2026, 14:02 - "
        if (preg_match('/^\[?(\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4},?\s+(\d{1,2}:\d{2})(?::\d{2})?(?:\s?[AP]M)?)\]?\s*-?\s*/iu', $line, $match)) {
            $time = $match[2];
            $line = substr($line, strlen($match[0]));
        } elseif (preg_match('/^\[(\d{1,2}:\d{2})(?:\s?[AP]M)?,\s*\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4}\]\s*/iu', $line, $match)) {
            // WhatsApp Web copy: "[14:02, 21/11/2026] "
            $time = $match[1];
            $line = substr($line, strlen($match[0]));
        } elseif (preg_match('/^\[?(\d{1,2}:\d{2})\]?\s+/u', $line, $match)) {
            $time = $match[1];
            $line = substr($line, strlen($match[0]));
        }

        // "Name: text". Names are short (Instagram handles may contain dots) and have no sentence punctuation,
        // and a URL ("https://…") is never split.
        if (preg_match('/^([^:\n]{1,40}?):\s+(.+)$/u', $line, $match) && ! preg_match('/[?!,]|https?$/u', $match[1]) && mb_substr_count($match[1], ' ') <= 3) {
            return [$time, trim($match[1]), trim($match[2])];
        }

        return [$time, null, $line];
    }

    /**
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $messages
     * @return list<array{author: string|null, fromShop: bool, text: string, time: string|null}>
     */
    private function markShopSide(array $messages, ?string $shopName): array
    {
        $authors = array_values(array_unique(array_filter(array_column($messages, 'author'))));

        if ($authors === []) {
            return $messages;
        }

        $shopAuthor = null;

        foreach ($authors as $author) {
            $normalized = mb_strtolower($author);

            if (in_array($normalized, self::SHOP_LABELS, true) || ($shopName !== null && $normalized === mb_strtolower($shopName))) {
                $shopAuthor = $author;

                break;
            }
        }

        // Two people and no label: buyers write first, so the other one is the shop.
        if ($shopAuthor === null && count($authors) === 2) {
            $shopAuthor = $authors[1];
        }

        return array_map(fn (array $message): array => [...$message, 'fromShop' => $shopAuthor !== null && $message['author'] === $shopAuthor], $messages);
    }
}
