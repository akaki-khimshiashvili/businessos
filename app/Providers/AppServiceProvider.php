<?php

namespace App\Providers;

use App\Rules\NotCommonPassword;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\SimulatedChatAnalyzer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Model;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Password::defaults(fn () => Password::min(8)->max(128)->rules([new NotCommonPassword]));
    }
}
