<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL does not index foreign keys by itself. These are the ones that get looked up (a customer's chats, a
 * product's waiting buyers, a post's targets) or walked when the row they point to is deleted.
 */
return new class extends Migration
{
    private const INDEXES = [
        'chat_conversations' => ['customer_id'],
        'orders' => ['chat_conversation_id'],
        'order_items' => ['variant_id'],
        'order_events' => ['shop_id'],
        'expenses' => ['recurring_expense_id'],
        'notifications' => ['shop_id'],
        'stock_requests' => ['product_id', 'product_variant_id', 'customer_id'],
        'posts' => ['product_id'],
        'post_targets' => ['post_id', 'channel_connection_id'],
        'ads' => ['product_id'],
        'account_posts' => ['product_id'],
        'product_photos' => ['shop_id'],
        'post_product_scans' => ['shop_id'],
        'support_messages' => ['support_request_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
                foreach ($columns as $column) {
                    $blueprint->index($column);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
                foreach ($columns as $column) {
                    $blueprint->dropIndex([$column]);
                }
            });
        }
    }
};
