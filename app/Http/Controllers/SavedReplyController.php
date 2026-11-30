<?php

namespace App\Http\Controllers;

use App\Http\Requests\Inbox\SaveSavedReplyRequest;
use App\Models\SavedReply;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * The team's ready answers, managed from the chat's reply box.
 */
class SavedReplyController extends Controller
{
    public function store(SaveSavedReplyRequest $request): RedirectResponse
    {
        Gate::authorize('create', SavedReply::class);

        SavedReply::create($this->cleaned($request));
        Inertia::flash('success', __('Reply saved.'));

        return back();
    }

    public function update(SaveSavedReplyRequest $request, SavedReply $savedReply): RedirectResponse
    {
        Gate::authorize('update', $savedReply);

        $savedReply->update($this->cleaned($request));
        Inertia::flash('success', __('Reply saved.'));

        return back();
    }

    public function destroy(SavedReply $savedReply): RedirectResponse
    {
        Gate::authorize('delete', $savedReply);

        $savedReply->delete();
        Inertia::flash('success', __('Reply deleted.'));

        return back();
    }

    /**
     * @return array{title: string, body: string}
     */
    private function cleaned(SaveSavedReplyRequest $request): array
    {
        return ['title' => trim((string) $request->validated('title')), 'body' => trim((string) $request->validated('body'))];
    }
}
