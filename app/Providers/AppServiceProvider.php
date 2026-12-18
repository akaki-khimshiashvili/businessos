<?php

namespace App\Providers;

use Anthropic\Client;
use App\Notifications\ShopDatabaseChannel;
use App\Rules\NotCommonPassword;
use App\Services\Assistant\AiUsageMeter;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ClaudeChatAssistant;
use App\Services\Assistant\RuleBasedChatAssistant;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\SimulatedChatAnalyzer;
use App\Services\Delivery\DeliveryServices;
use App\Services\Delivery\OnwayDelivery;
use App\Services\Delivery\OwnDelivery;
use App\Services\Health\Alerter;
use App\Services\Health\ErrorRecorder;
use App\Services\Website\Hosts\LocalSiteHost;
use App\Services\Website\Hosts\NetlifySiteHost;
use App\Services\Website\Hosts\SiteHost;
use App\Support\GeorgianDates;
use App\Support\GeorgianTranslator;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\DevCommands;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Dates keep their Georgian form inside translated sentences.
        $this->app->extend('translator', function (Translator $translator): GeorgianTranslator {
            $georgian = new GeorgianTranslator($translator->getLoader(), $translator->getLocale());
            $georgian->setFallback($translator->getFallback());

            return $georgian;
        });

        // One instance per request / queued job, reset between them.
        $this->app->scoped(CurrentShop::class);

        // Reads pasted buyer chats. Swap in a real AI implementation of ChatAnalyzer here once an API account exists.
        $this->app->bind(ChatAnalyzer::class, SimulatedChatAnalyzer::class);

        // Answers buyers in imported chats when the owner turns it on: Claude when an API key is set, else the rule-based one.
        // A stuck request must not hold the queue (every chat, notification and broadcast waits behind it): give up after 30s.
        // Every call's tokens and cost are recorded (AiUsageMeter).
        $this->app->singleton(AiUsageMeter::class);
        $this->app->singleton(Client::class, fn (Application $app): Client => new Client(
            apiKey: (string) config('services.anthropic.api_key'),
            requestOptions: ['timeout' => 30, 'maxRetries' => 2, 'middleware' => [$app->make(AiUsageMeter::class)]],
        ));
        $this->app->bind(ChatAssistant::class, fn (Application $app): ChatAssistant => filled(config('services.anthropic.api_key'))
            ? $app->make(ClaudeChatAssistant::class)
            : $app->make(RuleBasedChatAssistant::class));

        // One recorder per process: it guards against recording its own failures.
        $this->app->singleton(ErrorRecorder::class);
        // The delivery services an order can ship with; a new one is added here (see DeliveryService).
        $this->app->singleton(DeliveryServices::class, fn (Application $app): DeliveryServices => new DeliveryServices([
            $app->make(OwnDelivery::class),
            $app->make(OnwayDelivery::class),
        ]));

        // Stored notifications remember which shop they belong to.
        $this->app->bind(DatabaseChannel::class, ShopDatabaseChannel::class);

        // Shop websites go to Netlify when a token is set, else they are pages of this app.
        $this->app->bind(SiteHost::class, fn (Application $app): SiteHost => filled(config('services.netlify.token'))
            ? new NetlifySiteHost((string) config('services.netlify.token'))
            : new LocalSiteHost);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The Vite dev server is only reachable from this computer: through the dev tunnel, pages use the built assets.
        if ($this->app->environment('local') && ! in_array(request()->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            Vite::useHotFile(storage_path('framework/vite-hot-disabled'));
        }

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        GeorgianDates::usePlainCarbonNames();

        Password::defaults(fn () => Password::min(8)->max(128)->rules([new NotCommonPassword]));

        // A background job that gives up (AI replies, imports, notifications…) alerts the operators, once an hour per job.
        Queue::failing(function (JobFailed $event): void {
            $name = class_basename($event->job->resolveName());
            app(Alerter::class)->raise("job.{$name}", 'error', "Background job failed: {$name}",
                Str::limit($event->exception->getMessage(), 500)."\nRetry after fixing: php artisan queue:retry all",
                ['queue' => $event->job->getQueue(), 'exception' => $event->exception::class]);
        });

        // `php artisan dev`: run the scheduler (payment reminders) and pick up broadcasts within a second.
        DevCommands::artisan('schedule:work', 'scheduler');
        DevCommands::artisan('queue:listen --tries=1 --timeout=0 --sleep=1', 'queue');
    }
}
