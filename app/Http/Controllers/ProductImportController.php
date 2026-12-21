<?php

namespace App\Http\Controllers;

use App\Enums\ImportStatus;
use App\Http\Requests\Products\StartImportRequest;
use App\Http\Requests\Products\UploadImportRequest;
use App\Jobs\ImportProducts;
use App\Models\ProductImport;
use App\Services\Catalog\ImportAiAnalyzer;
use App\Services\Catalog\ImportColumnGuesser;
use App\Services\Catalog\SpreadsheetReader;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Spreadsheet import: upload → map columns with a preview → run in a queued job → results.
 */
class ProductImportController extends Controller
{
    public function create(): Response
    {
        Gate::authorize('create', ProductImport::class);

        $recent = ProductImport::query()->latest('id')->limit(5)->get()->map(fn (ProductImport $import): array => [
            'id' => $import->id,
            'name' => $import->original_name,
            'status' => $import->status->value,
            'createdCount' => $import->created_count,
            'updatedCount' => $import->updated_count,
            'date' => $import->created_at->locale(app()->getLocale())->translatedFormat('j F, H:i'),
        ]);

        return Inertia::render('Products/Import', ['recent' => $recent]);
    }

    public function store(UploadImportRequest $request, SpreadsheetReader $reader, CurrentShop $currentShop): RedirectResponse
    {
        $file = $request->spreadsheet();
        $extension = strtolower($file->getClientOriginalExtension());

        try {
            $preview = $reader->preview($file->getRealPath(), $extension, 20);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => __('We could not read this file. Save it as .xlsx or .csv with a header row and try again.')]);
        }

        if ($preview['total'] === 0) {
            throw ValidationException::withMessages(['file' => __('The file has a header row but no products under it.')]);
        }

        $shop = $currentShop->get();
        $mapping = app(ImportColumnGuesser::class)->guess($preview['headers'], $shop?->optionLabels() ?? []);
        $notes = null;

        // Claude reads the first rows like a person would; when it cannot, the column names above decide.
        $read = $shop !== null ? app(ImportAiAnalyzer::class)->analyze($shop, $file->getClientOriginalName(), $preview['headers'], $preview['rows']) : null;

        if ($read !== null) {
            $mapping = $read['mapping'];
            $notes = $read['notes'];
        }

        $path = $file->storeAs('imports/'.$currentShop->id(), Str::uuid()->toString().'.'.$extension, [
            'disk' => config('filesystems.default'),
            'visibility' => 'private',
        ]);

        $import = ProductImport::create([
            'user_id' => $request->user()?->id,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'headers' => $preview['headers'],
            'sample_rows' => array_slice($preview['rows'], 0, 5),
            'mapping' => $mapping,
            'header_row' => $preview['headerRow'],
            'ai_notes' => $notes,
            'status' => ImportStatus::Uploaded,
            'total_rows' => $preview['total'],
        ]);

        return redirect()->route('products.import.show', $import);
    }

    public function show(ProductImport $import): Response
    {
        Gate::authorize('view', $import);

        // Cost prices are money: people who may not see them cannot set them from a file either.
        $withCost = Gate::allows('viewFinancials', app(CurrentShop::class)->get());
        $mapping = $import->mapping;

        if (! $withCost && is_array($mapping)) {
            unset($mapping['cost_price']);
        }

        return Inertia::render('Products/ImportMapping', [
            'import' => [
                'id' => $import->id,
                'name' => $import->original_name,
                'status' => $import->status->value,
                'headers' => $import->headers,
                'sampleRows' => $import->sample_rows,
                'mapping' => $mapping,
                // null: the AI did not read this file (no key, or it failed), the columns were matched by their names.
                'aiNotes' => $import->ai_notes,
                'totalRows' => $import->total_rows,
                'createdCount' => $import->created_count,
                'updatedCount' => $import->updated_count,
                'failedCount' => $import->failed_count,
                'hiddenCount' => $import->hidden_count,
                // Stored untranslated by the queued job; shown in the viewer's language.
                'errors' => array_map(
                    fn (array $error): array => ['row' => $error['row'], 'message' => __($error['message'])],
                    $import->errors ?? [],
                ),
            ],
            'fields' => $withCost ? ProductImport::FIELDS : array_values(array_diff(ProductImport::FIELDS, ['cost_price'])),
        ]);
    }

    public function update(StartImportRequest $request, ProductImport $import): RedirectResponse
    {
        $mapping = $request->mapping();

        if (Gate::denies('viewFinancials', app(CurrentShop::class)->get())) {
            $mapping['cost_price'] = null;
        }

        $import->forceFill(['mapping' => $mapping, 'status' => ImportStatus::Queued])->save();

        ImportProducts::dispatch($import->id);

        return redirect()->route('products.import.show', $import);
    }

    public function destroy(ProductImport $import): RedirectResponse
    {
        Gate::authorize('update', $import);

        if ($import->status === ImportStatus::Uploaded) {
            Storage::disk(config('filesystems.default'))->delete($import->path);
            $import->delete();
        }

        return redirect()->route('products.import.create');
    }
}
