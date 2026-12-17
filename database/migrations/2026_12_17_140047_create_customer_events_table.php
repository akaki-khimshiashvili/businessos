<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The history of each person who wrote in. People saved before this get theirs from what their row already says.
     */
    public function up(): void
    {
        Schema::create('customer_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('detail', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('occurred_at');

            $table->index(['customer_id', 'occurred_at']);
        });

        DB::table('customers')->orderBy('id')->chunkById(500, function ($customers): void {
            $events = [];

            foreach ($customers as $customer) {
                $event = fn (string $type, mixed $at, ?string $detail = null, ?int $userId = null): array => [
                    'shop_id' => $customer->shop_id, 'customer_id' => $customer->id, 'type' => $type, 'detail' => $detail, 'user_id' => $userId, 'occurred_at' => $at,
                ];
                $events[] = $event('joined', $customer->created_at ?? now());

                if (in_array($customer->lead_level, ['hot', 'warm'], true)) {
                    $events[] = $event($customer->lead_level, $customer->lead_updated_at ?? $customer->updated_at ?? now(), $customer->lead_reason);
                }

                if ($customer->converted_at !== null) {
                    $events[] = $event('client', $customer->converted_at);
                }

                if ($customer->blacklisted_at !== null) {
                    $events[] = $event('blacklisted', $customer->blacklisted_at, $customer->blacklist_reason, $customer->blacklisted_by);
                }
            }

            DB::table('customer_events')->insert($events);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_events');
    }
};
