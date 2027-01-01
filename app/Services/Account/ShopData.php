<?php

namespace App\Services\Account;

use App\Models\Appointment;
use App\Models\AssistantQuestion;
use App\Models\AssistantQuestionTopic;
use App\Models\ChannelConnection;
use App\Models\ChatConsent;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\RecurringExpense;
use App\Models\Service;
use App\Models\ServiceRecord;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\TimeOff;
use App\Models\VisitTotal;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A shop's data as a whole: the export the owner can download at any time (the right to data portability), and the
 * erasure when the owner deletes the shop (everything at once: rows and files).
 */
class ShopData
{
    /** Folders that hold a shop's files, one subfolder per shop. */
    private const FILE_FOLDERS = ['chat-media', 'products', 'imports', 'category-photos', 'website-hero', 'website-logo'];

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * Everything the shop keeps in the app, in plain JSON-friendly arrays. Runs in the shop's context. Secrets
     * (access tokens) are left out; photos and videos are listed by file name.
     *
     * @return array<string, mixed>
     */
    public function export(Shop $shop): array
    {
        return $this->currentShop->runAs($shop, fn (): array => [
            'exported_at' => now()->toIso8601String(),
            'shop' => [
                ...$shop->only(['name', 'address', 'city', 'phone', 'created_at']),
                'settings' => collect($shop->settings ?? [])->except(['ai_reply_credits'])->all(),
            ],
            // Memberships are not shop-scoped automatically (see ShopMember): only this shop's.
            'team' => ShopMember::query()->where('shop_id', $shop->id)->with('user:id,name,email,phone')->get()->map(fn (ShopMember $member): array => [
                'name' => $member->user?->name,
                'email' => $member->user?->email,
                'phone' => $member->user?->phone,
                'role' => $member->role->value,
            ])->all(),
            // A clinic's own lists (empty for an online shop).
            'services' => Service::query()->orderBy('id')->get()->map(fn (Service $service): array => $service->attributesToArray())->all(),
            'doctors' => Doctor::query()->with(['hours', 'dateHours', 'services:id,name'])->orderBy('id')->get()->map(fn (Doctor $doctor): array => $doctor->toArray())->all(),
            'time_off' => TimeOff::query()->orderBy('id')->get()->map(fn (TimeOff $off): array => $off->attributesToArray())->all(),
            'appointments' => Appointment::query()->orderBy('id')->get()->map(fn (Appointment $appointment): array => $appointment->attributesToArray())->all(),
            // Visits older than a month: only the numbers of each day.
            'visit_totals' => VisitTotal::query()->orderBy('id')->get()->map(fn (VisitTotal $total): array => $total->attributesToArray())->all(),
            // A clinic's: what each patient had done, when and by whom.
            'service_records' => ServiceRecord::query()->orderBy('id')->get()->map(fn (ServiceRecord $record): array => $record->attributesToArray())->all(),
            'ai_knowledge' => KnowledgeEntry::query()->orderBy('id')->get()->map(fn (KnowledgeEntry $entry): array => $entry->attributesToArray())->all(),
            'products' => Product::query()->with('variants')->orderBy('id')->get()->map(fn (Product $product): array => [
                ...$product->only(['id', 'name', 'sku', 'sell_price', 'cost_price', 'is_active', 'created_at']),
                'variants' => $product->variants->map(fn ($variant): array => $variant->only(['size', 'color', 'stock_qty']))->all(),
            ])->all(),
            'customers' => Customer::query()->orderBy('id')->get()->map(fn (Customer $customer): array => $customer->attributesToArray())->all(),
            'orders' => Order::query()->with(['items', 'events'])->orderBy('id')->get()->map(fn (Order $order): array => [
                ...$order->attributesToArray(),
                'items' => $order->items->map(fn ($item): array => $item->attributesToArray())->all(),
                'events' => $order->events->map(fn ($event): array => $event->only(['type', 'payload', 'created_at']))->all(),
            ])->all(),
            'chats' => ChatConversation::query()->orderBy('id')->get()->map(fn (ChatConversation $chat): array => [
                ...$chat->only(['id', 'channel', 'status', 'intent', 'buyer_name', 'language', 'extracted', 'created_at', 'last_message_at']),
                'messages' => $chat->messages,
            ])->all(),
            'ai_consents' => ChatConsent::query()->orderBy('id')->get()->map(fn (ChatConsent $consent): array => $consent->attributesToArray())->all(),
            'assistant_question_topics' => AssistantQuestionTopic::query()->orderBy('id')->get()->map(fn (AssistantQuestionTopic $topic): array => $topic->attributesToArray())->all(),
            'assistant_questions' => AssistantQuestion::query()->orderBy('id')->get()->map(fn (AssistantQuestion $question): array => $question->attributesToArray())->all(),
            'expenses' => Expense::query()->orderBy('id')->get()->map(fn (Expense $expense): array => $expense->attributesToArray())->all(),
            'recurring_expenses' => RecurringExpense::query()->orderBy('id')->get()->map(fn (RecurringExpense $expense): array => $expense->attributesToArray())->all(),
            'connected_accounts' => ChannelConnection::query()->get()->map(fn (ChannelConnection $connection): array => $connection->only(['provider', 'name', 'username', 'created_at']))->all(),
        ]);
    }

    /**
     * Deletes the shop and everything in it: every table that belongs to a shop is removed with it (the database
     * cascades), then its photos, videos and import files.
     */
    public function erase(Shop $shop): void
    {
        DB::transaction(fn () => $shop->delete());

        $disk = Storage::disk(config('filesystems.default'));

        foreach (self::FILE_FOLDERS as $folder) {
            $disk->deleteDirectory("{$folder}/{$shop->id}");
        }
    }
}
