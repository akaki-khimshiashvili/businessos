<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a clinic's patient had done, when and by whom: the one line that is left when a visit is deleted. There is
     * deliberately no column for a note, a price, a phone number or the exact time.
     */
    public function up(): void
    {
        Schema::create('service_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('service_name')->nullable();
            // Only when it was for someone else, booked with this person's phone.
            $table->string('patient_name')->nullable();

            $table->index(['customer_id', 'date']);
            $table->index(['shop_id', 'customer_id']);
        });

        // When the owner last deleted all data of someone whose visits stayed in the calendar: those leave no record.
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('history_erased_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_records');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('history_erased_at');
        });
    }
};
