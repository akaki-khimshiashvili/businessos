<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Models\ProductImport;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Catalog\ProductImporter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs a mapped product import in the background, inside the import's own shop.
 */
class ImportProducts implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $importId) {}

    public function handle(CurrentShop $currentShop, ProductImporter $importer): void
    {
        $import = $this->import();

        if ($import === null || $import->status !== ImportStatus::Queued) {
            return;
        }

        $shop = Shop::query()->findOrFail($import->shop_id);

        $currentShop->runAs($shop, fn () => $importer->run($import));

        // Imported names get their English ones in the background.
        if (app(CatalogTranslator::class)->available()) {
            TranslateCatalog::dispatch($shop->id);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->import()?->forceFill([
            'status' => ImportStatus::Failed,
            'errors' => [['row' => 0, 'message' => 'The file could not be read. Check that it is a valid spreadsheet.']],
            'finished_at' => now(),
        ])->save();
    }

    private function import(): ?ProductImport
    {
        return ProductImport::withoutGlobalScope(ShopScope::class)->find($this->importId);
    }
}
