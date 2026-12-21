<?php

namespace App\Models;

use App\Enums\ImportStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\ProductImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * An uploaded product spreadsheet. The file lives on the private disk until the import finishes.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $user_id
 * @property string $path
 * @property string $original_name
 * @property list<string> $headers
 * @property list<list<string>> $sample_rows
 * @property array<string, int|null>|null $mapping Field name → column index
 * @property int $header_row The row of the file that holds the column names (rows above it, a title say, are skipped)
 * @property list<string>|null $ai_notes What the AI noticed in the file, in the shop's language; null when it did not read it
 * @property ImportStatus $status
 * @property int $total_rows
 * @property int $created_count
 * @property int $updated_count
 * @property int $failed_count
 * @property int $hidden_count Products saved hidden because the plan's product limit was full
 * @property list<array{row: int, message: string}>|null $errors Messages are untranslated English keys
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'user_id', 'path', 'original_name', 'headers', 'sample_rows', 'mapping', 'header_row', 'ai_notes', 'status', 'total_rows', 'created_count', 'updated_count', 'failed_count', 'hidden_count', 'errors', 'finished_at'])]
class ProductImport extends Model
{
    /** @use HasFactory<ProductImportFactory> */
    use BelongsToShop, HasFactory;

    use Prunable;

    /**
     * Fields a spreadsheet column can be mapped to. Only the name is required.
     */
    public const FIELDS = ['name', 'group', 'sku', 'category', 'description', 'size', 'color', 'stock', 'sell_price', 'cost_price'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'sample_rows' => 'array',
            'mapping' => 'array',
            'ai_notes' => 'array',
            'errors' => 'array',
            'status' => ImportStatus::class,
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Import files uploaded but never imported (config businessos.legal.retention.abandoned_import_days). Runs without a shop context, so the shop scope is lifted.
     *
     * @return Builder<ProductImport>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('status', ImportStatus::Uploaded)->where('created_at', '<', now()->subDays((int) config('businessos.legal.retention.abandoned_import_days')));
    }

    /**
     * Deletes the uploaded file before the import record.
     */
    protected function pruning(): void
    {
        Storage::disk(config('filesystems.default'))->delete($this->path);
    }
}
