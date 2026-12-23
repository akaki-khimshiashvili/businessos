<?php

namespace App\Http\Controllers\Clinic;

use App\Http\Controllers\Controller;
use App\Services\Assistant\FirstMessage;
use App\Services\Health\Alerter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * A clinic asks for its own first message to patients. Nothing changes until BusinessOS approves it in the console.
 */
class FirstMessageController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function store(Request $request, FirstMessage $firstMessage, Alerter $alerter): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $rule = fn (string $locale): array => ['nullable', 'string', 'min:10', 'max:'.FirstMessage::MAX_CHARS, 'not_regex:~[<>]|https?:|www\.~i',
            'required_without_all:'.implode(',', array_map(fn (string $other): string => 'texts.'.$other, array_values(array_diff(FirstMessage::LOCALES, [$locale]))))];

        $data = $request->validate(
            ['texts' => ['required', 'array:'.implode(',', FirstMessage::LOCALES)], ...collect(FirstMessage::LOCALES)->mapWithKeys(fn (string $locale): array => ['texts.'.$locale => $rule($locale)])->all()],
            [
                'texts.*.required_without_all' => __('Write the message in at least one language.'),
                'texts.*.not_regex' => __('Please write plain text without links. The link to the details is added by itself.'),
            ],
        );

        // In the order patients' languages are listed everywhere; a language left empty uses the standard message.
        $texts = collect(FirstMessage::LOCALES)->mapWithKeys(fn (string $locale): array => [$locale => trim((string) ($data['texts'][$locale] ?? ''))])->filter()->all();
        $support = $firstMessage->propose($shop, $request->user(), $texts, route('settings.shop'), Str::limit((string) $request->userAgent(), 500, ''));

        if ($support === null) {
            Inertia::flash('error', __('Your last change is still waiting for approval.'));

            return back();
        }

        Log::info('Clinic asked for its own first message', ['request_id' => $support->id, 'shop_id' => $shop->id]);

        $alerter->announce(
            sprintf('%s from %s', $support->category->label(), $shop->name),
            Str::limit($support->message, 1000)."\n\nApprove or decline it in the console.",
            rtrim((string) config('app.url'), '/').route('admin.requests.show', $support->id, false),
        );

        Inertia::flash('success', __('Sent for approval. Patients keep getting the current message until then.'));

        return back();
    }
}
