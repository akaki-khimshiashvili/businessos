<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What stays of visits deleted a month after they took place: numbers per day, no people.
     */
    public function up(): void
    {
        Schema::create('visit_totals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // "visit": by the day of the visit and its service (Money); "booking": by the day it was made and who made it.
            $table->string('basis', 10);
            $table->date('date');
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label')->nullable();
            $table->unsignedInteger('visits');
            $table->unsignedInteger('priced');
            $table->bigInteger('income');
            $table->unsignedInteger('no_shows');
            $table->bigInteger('no_show_loss');
            $table->unsignedInteger('cancelled');

            $table->index(['shop_id', 'basis', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_totals');
    }
};
