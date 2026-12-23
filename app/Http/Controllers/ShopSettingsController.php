<?php

namespace App\Http\Controllers;

use App\Enums\AppointmentKind;
use App\Enums\PaymentType;
use App\Enums\ShopFact;
use App\Enums\ShopType;
use App\Http\Requests\Settings\ConfirmPasswordRequest;
use App\Http\Requests\Settings\UpdateShopRequest;
use App\Jobs\PublishWebsite;
use App\Models\AssistantQuestion;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Notifications\MorningSummaryNotification;
use App\Services\Account\ShopData;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\FirstMessage;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Catalog\ShopTypeDetector;
use App\Services\Profile\ShopAutofill;
use App\Services\Reports\MorningSummary;
use App\Services\Website\Hosts\SiteHostException;
use App\Services\Website\WebsiteAddresses;
use App\Services\Website\WebsitePublisher;
use App\Support\Countries;
use App\Support\Money;
use App\Support\ShopTime;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShopSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ShopTypeDetector $shopType, private WebsitePublisher $publisher, private ShopAutofill $autofill, private MorningSummary $summary) {}

    public function edit(): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);
        // Shops from before detection existed catch up here, so the page always shows the current result.
        if ($shop->isShop()) {
            $this->shopType->refresh($shop);
        }

        // Not called "shop": that key is the shared current-shop prop (with the role) and must not be shadowed.
        return Inertia::render('Settings/Shop', [
            'details' => [
                ...$shop->only(['name', 'address', 'city']),
                // Georgian numbers come without the +995 prefix; others whole, with theirs.
                'phone' => $shop->phone !== null ? ($shop->isGeorgian() ? substr((string) PhoneNormalizer::format($shop->phone), 5) : PhoneNormalizer::format($shop->phone)) : null,
                'country' => $shop->country ?? Countries::GEORGIA,
                'currency' => $shop->currency()->value,
                'timezone' => $shop->timezone(),
                // What an appointments business does (null for every other business); the choices are in appointmentKinds.
                'appointmentKind' => $shop->isAppointments() ? $shop->appointmentKind()->value : null,
                'paymentDetails' => $shop->settings['payment_details'] ?? null,
                'paymentMethods' => array_map(fn (PaymentType $type): string => $type->value, $shop->paymentMethods()),
                'paymentLink' => $shop->paymentLink(),
                'deliveryFee' => isset($shop->settings['delivery_fee']) ? Money::toInput((int) $shop->settings['delivery_fee']) : null,
                // null = detected automatically; otherwise the type the owner picked.
                'type' => $shop->hasManualType() ? $shop->type()->value : null,
                // Everything the owner ticked (empty when detected automatically).
                'types' => $shop->hasManualType() ? array_map(fn (ShopType $kind): string => $kind->value, $shop->kinds()) : [],
                'detectedTypes' => ! $shop->isShop() ? [] : array_map(fn (ShopType $kind): string => $kind->value, $this->shopType->kinds($shop)),
                // What the products point to right now (null: no products yet, or a mixed catalog).
                'detectedType' => ! $shop->isShop() ? null : $this->shopType->detect($shop)?->value,
                'optionFirst' => $shop->settings['option_labels'][0] ?? null,
                'optionSecond' => $shop->settings['option_labels'][1] ?? null,
                'acceptsReturns' => $shop->acceptsReturns(),
                'returnPolicy' => $shop->returnPolicy(),
                'morningSummary' => $shop->wantsMorningSummary(),
                'morningSummaryHour' => $shop->morningSummaryHour(),
                'morningSummaryTopics' => $shop->morningSummaryTopics(),
                'deliveryZones' => array_map(fn (array $zone): array => ['name' => $zone['name'], 'fee' => Money::toInput($zone['fee'])], $shop->deliveryZones()),
                'deliverySlots' => $shop->deliverySlots(),
                'sameDayUntil' => $shop->sameDayUntil(),
                'faqItems' => $shop->faqItems(),
                // The assistant's first message: the owner's own (null = not written).
                'aiIntro' => $shop->assistantIntro(),
                'aiIntroOff' => $shop->assistantIntroIsOff(),
                // A clinic's first message, changed only through an approved request; null for everyone else.
                'fixedIntro' => $shop->isClinic() ? ChatConsentGate::question($shop, app()->getLocale()) : null,
                'websiteUrl' => $shop->websiteUrl(),
                // What the owner told the assistant about the shop, by ShopFact key.
                'facts' => collect(ShopFact::cases())->mapWithKeys(fn (ShopFact $fact): array => [$fact->value => $shop->fact($fact)])->all(),
            ],
            // A clinic's own first message: what patients see now, and the change that waits for approval.
            'firstMessage' => $shop->isClinic() ? $this->firstMessage($shop) : null,
            'appointmentKinds' => ! $shop->isAppointments() ? [] : array_map(fn (AppointmentKind $kind): array => ['value' => $kind->value, 'label' => __($kind->label())], AppointmentKind::choices()),
            // The card that fills the business in from Instagram, Facebook and the website. Polled while reading.
            'autofill' => fn (): array => $this->autofill->props($shop),
            // The summary as it stands now, every part of it: the page shows the ones the owner picked (shops only).
            'summaryRows' => fn (): array => $shop->isShop() ? MorningSummaryNotification::rows($this->summary->for($shop)) : [],
            'limits' => [
                'faqItems' => $shop->faqMaxItems(),
                'faqChars' => $shop->faqMaxChars(),
                'facts' => collect(ShopFact::cases())->mapWithKeys(fn (ShopFact $fact): array => [$fact->value => $fact->maxLength()])->all(),
            ],
            // Buyers' questions the assistant could not answer (shops only), newest first.
            'questions' => ! $shop->isShop() ? [] : AssistantQuestion::query()->latest('id')->get()->map(fn (AssistantQuestion $question): array => [
                'id' => $question->id,
                'question' => $question->question,
                'chatId' => $question->chat_conversation_id,
                'date' => ShopTime::local($question->created_at)->locale(app()->getLocale())->translatedFormat('j F, H:i'),
            ])->all(),
            // Every country with what it needs (calling code, currencies, usual time zone), for the "Where you sell" card.
            'countries' => array_map(fn (array $country): array => [
                ...$country,
                'timezones' => Countries::timezones($country['code']),
                'defaultTimezone' => Countries::defaultTimezone($country['code']),
            ], Countries::options(app()->getLocale())),
            // Each type's own names for the two options, shown as placeholders when the owner leaves them blank.
            'presets' => collect(ShopType::cases())->mapWithKeys(fn (ShopType $type): array => [
                $type->value => array_map(fn (string $label): string => __($label), $type->optionLabels()),
            ])->all(),
        ]);
    }

    /**
     * @return array{languages: list<array{locale: string, greeting: string, question: string, own: bool}>, pending: array{id: int, texts: array<string, string>, sentOn: string}|null, maxChars: int}
     */
    private function firstMessage(Shop $shop): array
    {
        $own = FirstMessage::own($shop);
        $pending = app(FirstMessage::class)->pending();

        return [
            'languages' => array_map(fn (string $locale): array => [
                'locale' => $locale,
                'greeting' => FirstMessage::greeting($shop, $locale),
                'question' => FirstMessage::question($shop, $locale),
                'own' => isset($own[$locale]),
            ], FirstMessage::LOCALES),
            'pending' => $pending === null ? null : [
                'id' => $pending->id,
                'texts' => $pending->proposal['texts'] ?? [],
                'sentOn' => ShopTime::local($pending->created_at)->locale(app()->getLocale())->translatedFormat('j F, H:i'),
            ],
            'maxChars' => FirstMessage::MAX_CHARS,
        ];
    }

    public function update(UpdateShopRequest $request, WebsiteAddresses $addresses): RedirectResponse
    {
        $shop = $this->currentShop->get();
        $oldName = $shop->name;

        $shop->update([
            ...$request->shopAttributes(),
            'settings' => [...($shop->settings ?? []), ...$request->settings()],
        ]);

        if ($request->wantsAutomaticType()) {
            $this->shopType->refresh($shop);
        }

        $website = ShopWebsite::query()->first();

        if ($website !== null && $shop->name !== $oldName) {
            $this->renameWebsite($shop, $website, $addresses);

            return back();
        }

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    /**
     * The shop has a new name: its website's address follows (when the owner keeps them in step), and a site on an
     * outside host is published again, so link previews show the new name.
     */
    private function renameWebsite(Shop $shop, ShopWebsite $website, WebsiteAddresses $addresses): void
    {
        try {
            $address = $addresses->followShopName($shop, $website);
        } catch (SiteHostException $exception) {
            Inertia::flash('error', $exception->isNameTaken()
                ? __('Saved. The website address for the new name is taken, so it kept the old one. Choose another on the Website page.')
                : __('Saved. The website address could not be changed right now: :reason', ['reason' => $exception->getMessage()]));

            return;
        }

        $website->refresh();

        if ($website->isPublic() && $website->status !== ShopWebsite::PUBLISHING && $this->publisher->host()->needsFiles()) {
            $website->update(['status' => ShopWebsite::PUBLISHING, 'error' => null]);
        }

        if ($website->status === ShopWebsite::PUBLISHING) {
            PublishWebsite::dispatch($website->id, auth()->id());
        }

        Inertia::flash('success', $address !== null
            ? __('Saved. The website moved to :address', ['address' => preg_replace('#^https?://#', '', $website->url ?? $this->publisher->host()->addressFor($address))])
            : __('Saved.'));
    }

    /**
     * Everything the shop keeps in the app, as one JSON file (the right to data portability).
     */
    public function export(ShopData $data): StreamedResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $name = Str::slug($shop->name) ?: 'shop';

        return response()->streamDownload(
            fn () => print (json_encode($data->export($shop), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            "{$name}-data-".now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * Deletes the shop and everything in it, at once. Confirmed with the owner's password; cannot be undone.
     */
    public function destroy(ConfirmPasswordRequest $request, ShopData $data): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $data->erase($shop);
        $request->session()->forget('current_shop_id');

        Inertia::flash('success', __('The shop and all its data were deleted.'));

        return redirect()->route('home');
    }
}
