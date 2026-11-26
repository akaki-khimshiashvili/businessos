<?php

namespace App\Http\Controllers;

use App\Models\DataDeletionRequest;
use App\Services\Legal\LegalDocuments;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public legal pages (no sign-in needed, as Meta and the law require): Privacy Policy, Terms, the data processing
 * agreement, and data deletion with the status of a Meta deletion request.
 */
class LegalController extends Controller
{
    public function __construct(private LegalDocuments $documents) {}

    public function privacy(): Response
    {
        return $this->page('privacy');
    }

    public function terms(): Response
    {
        return $this->page('terms');
    }

    public function dpa(): Response
    {
        return $this->page('dpa');
    }

    public function dataDeletion(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->query('code', '')));
        $deletion = $code !== '' ? DataDeletionRequest::query()->where('confirmation_code', $code)->first() : null;

        return $this->page('data-deletion', [
            'lookup' => [
                'code' => $code !== '' ? mb_substr($code, 0, 32) : null,
                'found' => $deletion !== null,
                'completedOn' => $deletion?->completed_at?->locale(app()->getLocale())->translatedFormat('j F Y'),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function page(string $slug, array $extra = []): Response
    {
        $locale = app()->getLocale();
        $document = $this->documents->render($slug, $locale);

        return Inertia::render('Legal/Document', [
            'slug' => $slug,
            'title' => $document['title'],
            'html' => $document['html'],
            'version' => (string) config('businessos.legal.version'),
            'documents' => array_map(fn (array $entry): array => [...$entry, 'href' => route('legal.'.$entry['slug'])], $this->documents->index($locale)),
            ...$extra,
        ]);
    }
}
