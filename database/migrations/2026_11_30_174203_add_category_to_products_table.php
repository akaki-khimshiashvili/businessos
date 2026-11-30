<?php

use App\Enums\ShopType;
use App\Services\Catalog\ProductCategories;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The shelf a product sits on ("Dresses", "Bags"…), which the shop's website groups and filters by. Existing products
     * get a guess from their name, in the app's default language.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('category', 60)->nullable()->after('name');
            $table->index(['shop_id', 'category']);
        });

        $categories = app(ProductCategories::class);
        $types = DB::table('shops')->pluck('settings', 'id')
            ->map(fn (?string $settings): ShopType => ShopType::tryFrom((string) (json_decode((string) $settings, true)['type'] ?? '')) ?? ShopType::Other);

        DB::table('products')->select(['id', 'shop_id', 'name'])->orderBy('id')->chunk(500, function ($products) use ($categories, $types): void {
            foreach ($products as $product) {
                $category = $categories->guess($product->name, $types[$product->shop_id] ?? ShopType::Other, config('app.locale'));

                if ($category !== null) {
                    DB::table('products')->where('id', $product->id)->update(['category' => $category]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'category']);
            $table->dropColumn('category');
        });
    }
};
