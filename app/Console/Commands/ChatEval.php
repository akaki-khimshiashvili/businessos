<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Order;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\Service;
use App\Models\Shop;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\IncomingMessage;
use App\Support\ChatEval\ChatEvalChecker;
use App\Support\ChatEval\ChatEvalContext;
use App\Support\ChatEval\ChatEvalFixtures;
use App\Support\ChatEval\ChatEvalResult;
use App\Support\ChatEval\ChatEvalScenarios;
use App\Support\Tenancy\CurrentShop;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Runs the saved chat scenarios (tests/Eval/scenarios) against the real AI, on fresh "EVAL " businesses in the dev
 * database with the clock frozen at a fixed Tuesday 10:00, and checks only deterministic outcomes. It costs real AI
 * calls and so is never part of the test suite. SMS never leaves: the log driver is forced.
 */
#[Signature('chat:eval
    {--only= : Comma-separated scenario ids}
    {--kind= : Only this business (clinic, shop, responder, appointments, or a kind such as auto)}
    {--language= : Only this buyer language (ka, latin-ka, en, ru)}
    {--limit= : Run at most this many scenarios}
    {--repeat=1 : Run every scenario this many times to measure flakiness}
    {--min-rate=0.85 : Exit with failure when the pass rate is below this (0-1)}
    {--keep : Keep the EVAL businesses and their chats afterwards for a look}')]
#[Description('Run the saved AI chat scenarios against the real AI and print the pass rate (costs AI calls)')]
class ChatEval extends Command
{
    /** Tuesday, 10:00 in Tbilisi: Monday-Saturday hours, Sunday closed, the holiday on Friday. */
    private const FROZEN_NOW = '2027-02-09 10:00';

    private const TIMEZONE = 'Asia/Tbilisi';

    public function handle(ChannelMessageIngestor $ingestor, CurrentShop $currentShop): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('chat:eval makes test businesses and never runs in production.');

            return self::FAILURE;
        }

        $scenarios = $this->selected();

        if ($scenarios === []) {
            $this->components->error('No scenario matches.');

            return self::FAILURE;
        }

        $problems = array_merge(...array_map(ChatEvalScenarios::problems(...), $scenarios));

        if ($problems !== []) {
            $this->components->error("The scenarios are malformed:\n".implode("\n", $problems));

            return self::FAILURE;
        }

        // Nothing can reach a phone from here.
        config(['queue.default' => 'sync', 'services.sms.driver' => 'log', 'services.sms.enabled' => false]);
        Model::preventLazyLoading(false);

        $repeat = max(1, (int) $this->option('repeat'));
        $now = CarbonImmutable::parse(self::FROZEN_NOW, self::TIMEZONE);
        $checker = new ChatEvalChecker;
        $rows = [];
        $failures = [];
        $passed = 0;
        $total = 0;

        ChatEvalFixtures::cleanUp();
        $fixtures = new ChatEvalFixtures($currentShop, $now);

        try {
            foreach ($scenarios as $scenario) {
                $good = 0;
                $firstFailure = null;

                for ($run = 1; $run <= $repeat; $run++) {
                    $result = $this->play($scenario, $run, $fixtures, $ingestor, $currentShop, $now);
                    $failed = $this->failures($scenario, $result, $checker);
                    $total++;

                    if ($failed === []) {
                        $good++;
                        $passed++;
                    } elseif ($firstFailure === null) {
                        $firstFailure = ['failed' => $failed, 'result' => $result];
                    }

                    $this->output->write($failed === [] ? '<info>.</info>' : '<fg=red>F</>');
                }

                $rows[] = [$scenario['id'], $scenario['business'], $scenario['language'], $repeat > 1 ? "{$good}/{$repeat}" : ($good === 1 ? 'PASS' : 'FAIL')];

                if ($firstFailure !== null) {
                    $failures[] = [$scenario, $firstFailure['failed'], $firstFailure['result']];
                }
            }
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();

            if (! $this->option('keep')) {
                ChatEvalFixtures::cleanUp();
            }
        }

        $this->newLine(2);
        $this->table(['Scenario', 'Business', 'Language', 'Result'], $rows);

        foreach ($failures as [$scenario, $failed, $result]) {
            $this->components->error("{$scenario['id']} ({$scenario['business']}, {$scenario['language']})");

            foreach ($failed as $message) {
                $this->line("  x {$message}");
            }

            foreach ($result->turns as $index => $turn) {
                $this->line('  BUYER '.($index + 1).': '.$turn['buyer']);

                foreach ($turn['replies'] ?: ['<no reply>'] as $reply) {
                    $this->line('    AI: '.str_replace("\n", "\n        ", $reply));
                }
            }

            $this->line('  handler='.($result->handler ?? '-').' handoff='.($result->handoffReason ?? '-'));
        }

        $rate = $passed / max(1, $total);
        $minimum = (float) $this->option('min-rate');
        $this->components->info(sprintf('%d of %d runs passed (%.0f%%), minimum %.0f%%.', $passed, $total, $rate * 100, $minimum * 100));

        return $rate >= $minimum ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function selected(): array
    {
        $scenarios = ChatEvalScenarios::all();
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $kind = (string) $this->option('kind');
        $language = (string) $this->option('language');

        $scenarios = array_values(array_filter($scenarios, fn (array $scenario): bool => ($only === [] || in_array($scenario['id'], $only, true))
            && ($kind === '' || ChatEvalScenarios::inKind($scenario, $kind))
            && ($language === '' || $scenario['language'] === $language)));

        return $this->option('limit') !== null ? array_slice($scenarios, 0, max(0, (int) $this->option('limit'))) : $scenarios;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return list<string>
     */
    private function failures(array $scenario, ChatEvalResult $result, ChatEvalChecker $checker): array
    {
        $failed = array_map(fn (string $error): string => "exception: {$error}", $result->errors);

        foreach ($scenario['expect'] as $check) {
            if (($message = $checker->run($check, $result)) !== null) {
                $failed[] = $message;
            }
        }

        return $failed;
    }

    /**
     * Plays one scenario on a reset business: every buyer message goes through the same ingestor a real channel
     * message does, one buyer handle per run.
     *
     * @param  array<string, mixed>  $scenario
     */
    private function play(array $scenario, int $run, ChatEvalFixtures $fixtures, ChannelMessageIngestor $ingestor, CurrentShop $currentShop, CarbonImmutable $now): ChatEvalResult
    {
        $business = (string) $scenario['business'];
        ['shop' => $shop, 'connection' => $connection] = $fixtures->for($business);
        $fixtures->reset($business);
        $this->freeze($now);

        if (isset($scenario['setup'])) {
            ($scenario['setup'])(new ChatEvalContext($shop, $now));
        }

        $handle = 'eval-'.Str::slug((string) $scenario['id']).'-'.$run.'-'.Str::lower(Str::random(6));
        $conversation = fn (): ?ChatConversation => ChatConversation::withoutGlobalScope(ShopScope::class)
            ->where('channel_connection_id', $connection->id)->where('external_thread_id', $handle)->first();
        $turns = [];
        $errors = [];

        foreach ($scenario['turns'] as $index => $text) {
            $this->freeze($now->addSeconds(30 * $index));
            $before = count($conversation()?->messages ?? []);

            try {
                $ingestor->ingest(new IncomingMessage($connection->provider, $connection->external_id, $handle, 'eval-'.Str::uuid(), $text, false, now()));
            } catch (\Throwable $exception) {
                $errors[] = $exception->getMessage();
            }

            $fresh = array_slice($conversation()?->messages ?? [], $before);
            $turns[] = [
                'buyer' => $text,
                'replies' => array_values(array_map(fn (array $message): string => (string) ($message['text'] ?? ''), array_filter($fresh, fn (array $message): bool => (bool) ($message['fromShop'] ?? false)))),
            ];
        }

        $this->freeze($now);
        $chat = $conversation();

        return new ChatEvalResult(
            turns: $turns,
            appointments: $chat === null ? [] : $this->appointments($shop, $now, $chat->id),
            allAppointments: $this->appointments($shop, $now, null),
            orders: $chat === null ? [] : $this->orders($chat->id),
            handler: $chat?->handler,
            handoffReason: $chat?->handoff_reason?->value,
            now: $now,
            errors: $errors,
            names: $this->names($shop),
            orderDraft: $chat === null || ($chat->extracted['items'] ?? []) === [] ? null : $chat->extracted,
        );
    }

    private function freeze(CarbonImmutable $moment): void
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function appointments(Shop $shop, CarbonImmutable $now, ?int $chatId): array
    {
        $today = $now->setTimezone(self::TIMEZONE)->startOfDay();

        return Appointment::withoutGlobalScopes()->with(['doctor' => fn ($query) => $query->withoutGlobalScopes()])->where('shop_id', $shop->id)
            ->when($chatId !== null, fn ($query) => $query->where('chat_conversation_id', $chatId))
            ->orderBy('starts_at')->orderBy('id')->get()
            ->map(function (Appointment $appointment) use ($today, $shop): array {
                $start = $appointment->starts_at->setTimezone($shop->timezone());
                $end = $appointment->ends_at->setTimezone($shop->timezone());

                return [
                    'id' => $appointment->id,
                    'doctor_id' => $appointment->doctor_id,
                    'doctor' => (string) $appointment->doctor?->name,
                    'service' => (string) $appointment->service_name,
                    'minutes' => (int) $start->diffInMinutes($end),
                    'date' => $start->toDateString(),
                    'time' => $start->format('H:i'),
                    'end' => $end->format('H:i'),
                    'weekday' => $start->dayOfWeekIso,
                    'day' => (int) $today->diffInDays($start->startOfDay()),
                    'name' => (string) $appointment->patient_name,
                    'phone' => (string) $appointment->patient_phone,
                    'status' => $appointment->status->value,
                ];
            })->all();
    }

    /**
     * The business's own names, which the buyer may see in English whatever language the chat is in.
     *
     * @return list<string>
     */
    private function names(Shop $shop): array
    {
        $names = [$shop->name];

        foreach ([Service::class, Doctor::class, Product::class] as $model) {
            $names = [...$names, ...$model::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('name')->all()];
        }

        return array_values(array_filter(array_map('strval', $names)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orders(int $chatId): array
    {
        return Order::withoutGlobalScopes()->with(['items' => fn ($query) => $query->withoutGlobalScopes()])->where('chat_conversation_id', $chatId)->get()
            ->map(fn (Order $order): array => ['number' => $order->number, 'status' => $order->status->value, 'items' => $order->items->count()])->all();
    }
}
