<?php

use App\Enums\ImportStatus;
use App\Jobs\ImportProducts;
use App\Models\Product;
use App\Models\ProductImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    Storage::fake('local');
});

function csvUpload(string $contents, string $name = 'products.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

const PRODUCTS_CSV = <<<'CSV'
დასახელება,არტიკული,ზომა,ფერი,რაოდენობა,ფასი,თვითღირებულება
საზაფხულო კაბა,DR-1,S,თეთრი,3,"69,50",28
საზაფხულო კაბა,DR-1,M,თეთრი,5,"69,50",28
ჯინსი,,30,ლურჯი,2,89,35
ჯინსი,,32,ლურჯი,4,89,35
,,M,,1,10,5
ჩანთა,,,,abc,40,20
CSV;

/**
 * Upload the CSV as the owner and return the created import.
 */
function uploadImport(object $test, mixed $owner, string $csv = PRODUCTS_CSV): ProductImport
{
    $test->actingAs($owner)->post('/products/import', ['file' => csvUpload($csv)])->assertSessionHasNoErrors();

    return ProductImport::withoutGlobalScopes()->latest('id')->firstOrFail();
}

it('reads the header and sample rows and guesses the columns', function () {
    [$owner] = ownerWithShop();

    $import = uploadImport($this, $owner);

    expect($import->status)->toBe(ImportStatus::Uploaded)
        ->and($import->total_rows)->toBe(6)
        ->and($import->headers[0])->toBe('დასახელება')
        ->and($import->mapping)->toMatchArray(['name' => 0, 'sku' => 1, 'size' => 2, 'color' => 3, 'stock' => 4, 'sell_price' => 5, 'cost_price' => 6]);

    Storage::disk('local')->assertExists($import->path);

    $this->actingAs($owner)->get("/products/import/{$import->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Products/ImportMapping')
        ->has('import.sampleRows', 5)
        ->where('import.status', 'uploaded'));
});

it('queues the import once the columns are confirmed', function () {
    Queue::fake();
    [$owner] = ownerWithShop();
    $import = uploadImport($this, $owner);

    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping])->assertRedirect();

    Queue::assertPushed(ImportProducts::class, fn (ImportProducts $job) => $job->importId === $import->id);
    expect($import->fresh()->status)->toBe(ImportStatus::Queued);
});

it('groups rows into products with variants and reports bad rows', function () {
    [$owner, $shop] = ownerWithShop();
    $import = uploadImport($this, $owner);

    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping]);

    $import->refresh();
    $products = inShop($shop, fn () => Product::with('variants')->orderBy('name')->get());

    expect($import->status)->toBe(ImportStatus::Finished)
        ->and($import->created_count)->toBe(2)
        ->and($import->failed_count)->toBe(2)
        ->and(collect($import->errors)->pluck('row')->all())->toBe([6, 7])
        ->and($products->pluck('name')->sort()->values()->all())->toBe(collect(['ჯინსი', 'საზაფხულო კაბა'])->sort()->values()->all());

    $dress = $products->firstWhere('sku', 'DR-1');
    expect($dress->sell_price)->toBe(6950)
        ->and($dress->cost_price)->toBe(2800)
        ->and($dress->variants->pluck('stock_qty', 'size')->all())->toBe(['S' => 3, 'M' => 5]);

    $jeans = $products->firstWhere('name', 'ჯინსი');
    expect($jeans->sku)->toBeNull()
        ->and($jeans->variants->pluck('stock_qty', 'size')->all())->toBe(['30' => 2, '32' => 4]);

    Storage::disk('local')->assertMissing($import->path);

    // The job stores untranslated messages; each viewer sees them in their own language.
    $owner->forceFill(['locale' => 'ka'])->save();
    $this->actingAs($owner)->get("/products/import/{$import->id}")->assertInertia(fn (Assert $page) => $page
        ->where('import.errors.0.message', 'პროდუქტის დასახელება ცარიელია.'));
});

it('updates existing products instead of duplicating them', function () {
    [$owner, $shop] = ownerWithShop();
    $existing = inShop($shop, fn () => Product::factory()->withVariants(['S'], 1)->create(['shop_id' => $shop->id, 'sku' => 'DR-1', 'sell_price' => 5000]));

    $import = uploadImport($this, $owner, "SKU;Name;Size;Stock;Price\nDR-1;კაბა;S;9;75\nDR-1;კაბა;XL;2;75\n");
    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping]);

    $existing->refresh();

    expect($import->fresh())->created_count->toBe(0)->updated_count->toBe(1)
        ->and(inShop($shop, fn () => Product::count()))->toBe(1)
        ->and($existing->sell_price)->toBe(7500)
        ->and($existing->name)->not->toBe('კაბა')
        ->and(inShop($shop, fn () => $existing->variants()->pluck('stock_qty', 'size')->all()))->toBe(['S' => 9, 'XL' => 2]);
});

it('reads semicolon-separated CSV exported by Georgian Excel', function () {
    [$owner] = ownerWithShop();

    $import = uploadImport($this, $owner, "Name;Price\nკაბა;45\n");

    expect($import->headers)->toBe(['Name', 'Price'])
        ->and($import->sample_rows)->toBe([['კაბა', '45']]);
});

it('imports Excel .xlsx files with numeric cells', function () {
    [$owner, $shop] = ownerWithShop();
    $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Наименование', 'Размер', 'Остаток', 'Цена']));
    $writer->addRow(Row::fromValues(['Платье', 'M', 4, 59.9]));
    $writer->addRow(Row::fromValues(['Платье', 'L', 2, 59.9]));
    $writer->close();

    $this->actingAs($owner)->post('/products/import', ['file' => new UploadedFile($path, 'catalog.xlsx', null, null, true)])->assertSessionHasNoErrors();
    $import = ProductImport::withoutGlobalScopes()->latest('id')->firstOrFail();
    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping]);

    $product = inShop($shop, fn () => Product::with('variants')->sole());

    expect($product->name)->toBe('Платье')
        ->and($product->sell_price)->toBe(5990)
        ->and($product->variants->pluck('stock_qty', 'size')->all())->toBe(['M' => 4, 'L' => 2]);

    @unlink($path);
});

it('requires a name column', function () {
    [$owner] = ownerWithShop();
    $import = uploadImport($this, $owner);

    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => ['name' => null, 'sell_price' => 5]])
        ->assertSessionHasErrors('mapping.name');
});

it('refuses files that are not spreadsheets or have no rows', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/products/import', ['file' => UploadedFile::fake()->create('photo.png', 10, 'image/png')])->assertSessionHasErrors('file');
    $this->actingAs($owner)->post('/products/import', ['file' => csvUpload("Name,Price\n")])->assertSessionHasErrors('file');

    expect(ProductImport::withoutGlobalScopes()->count())->toBe(0);
});

it('does not start the same import twice', function () {
    [$owner] = ownerWithShop();
    $import = uploadImport($this, $owner);
    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping]);

    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping])->assertSessionHasErrors('mapping');
});

it('keeps staff without products access out of imports', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['products' => false]);
    $import = uploadImport($this, $owner);

    $this->actingAs($staff)->get('/products/import')->assertForbidden();
    $this->actingAs($staff)->post('/products/import', ['file' => csvUpload(PRODUCTS_CSV)])->assertForbidden();
    $this->actingAs($staff)->get("/products/import/{$import->id}")->assertForbidden();
    $this->actingAs($staff)->put("/products/import/{$import->id}", ['mapping' => $import->mapping])->assertForbidden();
});

it('recognises the columns of our template for any kind of shop, and the shop’s own option names', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['type' => 'cosmetics']]);

    // The template's header row for a cosmetics shop (volume and shade instead of size and color).
    $import = uploadImport($this, $owner, "სახელი,არტიკული,მოცულობა,ელფერი,მარაგი,ფასი,თვითღირებულება\nსახის კრემი,CR-05,50 ml,,8,45,20\n");

    expect($import->mapping)->toMatchArray(['name' => 0, 'sku' => 1, 'size' => 2, 'color' => 3, 'stock' => 4, 'sell_price' => 5, 'cost_price' => 6]);

    // An owner who calls the first option "ფორმატი" gets that column picked too.
    $shop->update(['settings' => ['type' => 'other', 'option_labels' => ['ფორმატი', null]]]);
    $custom = uploadImport($this, $owner, "სახელი,ფორმატი,მარაგი\nკალენდარი,A4,10\n");

    expect($custom->mapping)->toMatchArray(['name' => 0, 'size' => 1, 'stock' => 2]);
});

it('keeps cost prices out of imports for staff without money access', function () {
    [$owner, $shop] = ownerWithShop();
    $ownersImport = uploadImport($this, $owner);
    $staff = staffOf($shop);

    // Someone else's file shows its rows, cost column included.
    $this->actingAs($staff)->get("/products/import/{$ownersImport->id}")->assertForbidden();

    $import = uploadImport($this, $staff);
    expect($import->mapping['cost_price'])->not->toBeNull();

    $this->actingAs($staff)->get("/products/import/{$import->id}")->assertInertia(fn (Assert $page) => $page
        ->where('fields', fn ($fields) => ! collect($fields)->contains('cost_price'))
        ->missing('import.mapping.cost_price'));

    $this->actingAs($staff)->put("/products/import/{$import->id}", ['mapping' => $import->mapping])->assertRedirect();
    expect($import->fresh()->mapping['cost_price'])->toBeNull();

    // With money access they may open others' imports and set cost prices.
    $this->actingAs(staffWith($shop, ['money' => true]))->get("/products/import/{$ownersImport->id}")->assertInertia(fn (Assert $page) => $page
        ->where('fields', fn ($fields) => collect($fields)->contains('cost_price')));
});

it('saves new products over the plan’s limit hidden and says how many', function () {
    config(['businessos.plans.start.products' => 1]);
    [$owner, $shop] = ownerWithShop();
    $import = uploadImport($this, $owner);

    $this->actingAs($owner)->put("/products/import/{$import->id}", ['mapping' => $import->mapping]);

    $import->refresh();
    $products = inShop($shop, fn () => Product::query()->orderBy('id')->get());

    expect($import->status)->toBe(ImportStatus::Finished)
        ->and($import->created_count)->toBe(2)
        ->and($import->hidden_count)->toBe(1)
        ->and($products->pluck('is_active')->all())->toBe([true, false])
        ->and($products->pluck('hidden_by_limit')->all())->toBe([false, true]);

    $this->actingAs($owner)->get("/products/import/{$import->id}")->assertInertia(fn (Assert $page) => $page->where('import.hiddenCount', 1));
});
