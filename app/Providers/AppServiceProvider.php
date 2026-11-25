<?php

namespace App\Providers;

use Anthropic\Client;
use App\Notifications\ShopDatabaseChannel;
use App\Rules\NotCommonPassword;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ClaudeChatAssistant;
use App\Services\Assistant\RuleBasedChatAssistant;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\SimulatedChatAnalyzer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\DevCommands;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request / queued job, reset between them.
        $this->app->scoped(CurrentShop::class);

        // Reads pasted buyer chats. Swap in a real AI implementation of ChatAnalyzer here once an API account exists.
        $this->app->bind(ChatAnalyzer::class, SimulatedChatAnalyzer::class);

        // Answers buyers in imported chats when the owner turns it on: Claude when an API key is set, else the rule-based one.
        // A stuck request must not hold the queue (every chat, notification and broadcast waits behind it): give up after 30s.
        $this->app->singleton(Client::class, fn (): Client => new Client(apiKey: (string) config('services.anthropic.api_key'), requestOptions: ['timeout' => 30, 'maxRetries' => 2]));
        $this->app->bind(ChatAssistant::class, fn (Application $app): ChatAssistant => filled(config('services.anthropic.api_key'))
            ? $app->make(ClaudeChatAssistant::class)
            : $app->make(RuleBasedChatAssistant::class));

        // Stored notifications remember which shop they belong to.
        $this->app->bind(DatabaseChannel::class, ShopDatabaseChannel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Password::defaults(fn () => Password::min(8)->max(128)->rules([new NotCommonPassword]));

        // `php artisan dev`: run the scheduler (payment reminders) and pick up broadcasts within a second.
        DevCommands::artisan('schedule:work', 'scheduler');
        DevCommands::artisan('queue:listen --tries=1 --timeout=0 --sleep=1', 'queue');
    }
}
