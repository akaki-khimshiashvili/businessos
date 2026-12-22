<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cost can belong to one doctor or specialist of a booking business (their salary, their materials).
     */
    public function up(): void
    {
        foreach (['expenses', 'recurring_expenses'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('doctor_id')->nullable()->index()->constrained('doctors')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['expenses', 'recurring_expenses'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('doctor_id');
            });
        }
    }
};
