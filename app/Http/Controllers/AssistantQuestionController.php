<?php

namespace App\Http\Controllers;

use App\Http\Requests\Settings\AnswerAssistantQuestionRequest;
use App\Models\AssistantQuestion;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * The buyers' questions the AI assistant could not answer, on Shop details.
 */
class AssistantQuestionController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    /**
     * The owner's answer joins the common questions, so the assistant gives it next time.
     */
    public function answer(AnswerAssistantQuestionRequest $request, AssistantQuestion $assistantQuestion): RedirectResponse
    {
        $shop = $this->currentShop->get();

        DB::transaction(function () use ($request, $assistantQuestion, $shop): void {
            $shop->update(['settings' => [...($shop->settings ?? []), 'faq' => [...$shop->faqItems(), $request->faqItem()]]]);
            $assistantQuestion->delete();
        });

        Inertia::flash('success', __('Answer saved. The assistant will use it from now on.'));

        return back();
    }

    public function destroy(AssistantQuestion $assistantQuestion): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $assistantQuestion->delete();

        return back();
    }
}
