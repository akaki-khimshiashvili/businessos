<?php

namespace App\Services\Chat;

/**
 * Reads a pasted buyer chat and works out what it is about and which order details it contains.
 *
 * The app ships with SimulatedChatAnalyzer (rules, no API key, no cost). A real AI analyzer
 * implements this same contract and is bound in AppServiceProvider instead; nothing else changes.
 * Implementations run inside the current shop, so they may read its catalog.
 */
interface ChatAnalyzer
{
    public function analyze(string $transcript): ChatAnalysis;

    /**
     * The same reading for messages that already arrive split up (imported from Facebook / Instagram).
     * Only the messages passed in are read: for a long thread, that is the current request.
     *
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $messages
     */
    public function analyzeMessages(array $messages): ChatAnalysis;

    /**
     * Short id stored with each result, so the UI can say which analyzer read the chat.
     */
    public function name(): string;
}
