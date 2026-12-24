<?php

namespace App\Services\Assistant;

use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Models\Shop;
use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The first message a clinic's patients get: a greeting, then the consent question with its link.
 *
 * A clinic can ask for a greeting of its own. It is used only once BusinessOS approves it in the console (the request
 * is a SupportRequest with a proposal). The consent question is always the app's own: the patient's yes rests on it.
 */
class FirstMessage
{
    public const LOCALES = ['ka', 'en', 'ru'];

    public const MAX_CHARS = 300;

    /** The key in the shop's settings. Written here only, never by the settings forms. */
    private const SETTING = 'first_message';

    public static function text(Shop $shop, string $locale): string
    {
        $own = self::own($shop)[$locale] ?? null;

        return $own === null ? self::standard($shop, $locale) : $own."\n\n".self::question($shop, $locale);
    }

    /**
     * The greeting patients see now, without the consent question.
     */
    public static function greeting(Shop $shop, string $locale): string
    {
        return self::own($shop)[$locale] ?? explode("\n\n", self::standard($shop, $locale))[0];
    }

    /**
     * The clinic's approved greetings; a language it has none for uses the standard message.
     *
     * @return array<string, string>
     */
    public static function own(Shop $shop): array
    {
        return array_map(fn (string $text): string => str_replace(':clinic', $shop->name, $text), $shop->settings[self::SETTING]['texts'] ?? []);
    }

    /**
     * The question under a clinic's own greeting. It says by itself what the consent is for, whatever the greeting says.
     */
    public static function question(Shop $shop, string $locale): string
    {
        return __("“Yes” means you are 18+ and agree to our AI assistant using your data, including health information, to answer you and help you book a visit. For a child, a parent should answer.\n\nDetails: :link", ['link' => ChatConsentGate::pageUrl($shop, $locale)], $locale);
    }

    /**
     * @param  array<string, string>  $texts  By locale
     */
    public function propose(Shop $shop, ?User $user, array $texts, ?string $pageUrl, string $userAgent): ?SupportRequest
    {
        return DB::transaction(function () use ($shop, $user, $texts, $pageUrl, $userAgent): ?SupportRequest {
            Shop::query()->lockForUpdate()->findOrFail($shop->id);

            if ($this->pending() !== null) {
                return null;
            }

            return SupportRequest::query()->create([
                'user_id' => $user?->id,
                'category' => SupportCategory::FirstMessage,
                'subject' => __('A new first message to patients'),
                'message' => implode("\n\n", array_map(fn (string $locale, string $text): string => mb_strtoupper($locale).': '.$text, array_keys($texts), $texts)),
                'status' => SupportStatus::New,
                'page_url' => $pageUrl,
                'user_agent' => $userAgent,
                'proposal' => ['texts' => $texts, 'decision' => null],
            ]);
        });
    }

    /**
     * The current clinic's change that waits for an answer.
     */
    public function pending(): ?SupportRequest
    {
        return SupportRequest::query()->where('category', SupportCategory::FirstMessage)->latest('id')->get()
            ->first(fn (SupportRequest $request): bool => $request->hasOpenProposal());
    }

    /**
     * The proposed greetings become the clinic's own. Call inside a transaction.
     */
    public function approve(SupportRequest $request, ?string $adminEmail): void
    {
        $shop = Shop::query()->lockForUpdate()->findOrFail($request->shop_id);

        $shop->update(['settings' => [...($shop->settings ?? []), self::SETTING => [
            // The name follows the clinic when it is renamed.
            'texts' => array_map(fn (string $text): string => str_replace($shop->name, ':clinic', $text), $request->proposal['texts'] ?? []),
            'approved_at' => now()->toIso8601String(),
            'approved_by' => $adminEmail,
        ]]]);
    }

    private static function standard(Shop $shop, string $locale): string
    {
        return __("Hello! 😊 I am the AI assistant of :clinic. I can answer questions and help you book a visit.\n\n“Yes” means you are 18+ and agree to us using your data, including health information, for this. For a child, a parent should answer.\n\nDetails: :link", ['clinic' => $shop->name, 'link' => ChatConsentGate::pageUrl($shop, $locale)], $locale);
    }
}
