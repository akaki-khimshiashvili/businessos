<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop's own website: its address, the template it looks like and where it is hosted. The products on it are read
     * live from the catalog, so only the address and the look need publishing.
     */
    public function up(): void
    {
        Schema::create('shop_websites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            // The name in the address: "ninos-butiki" → ninos-butiki.netlify.app. Unique across all shops.
            $table->string('subdomain', 63)->unique();
            $table->string('template', 20);
            // {tagline, about, show_sold_out, contacts: {instagram, messenger, whatsapp}}
            $table->json('settings')->nullable();
            $table->string('status', 20);
            // Where it is hosted (netlify | local), the host's id for the site, and the public address.
            $table->string('host', 20);
            $table->string('host_site_id')->nullable();
            $table->string('url')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_websites');
    }
};
