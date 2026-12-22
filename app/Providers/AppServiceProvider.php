<?php

namespace App\Providers;

use Anthropic\Client;
use App\Http\Middleware\AuthorizeInertiaDevTools;
use App\Http\Middleware\LocalHostOnly;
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
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\UbillSmsProvider;
use App\Services\Website\Hosts\LocalSiteHost;
use App\Services\Website\Hosts\NetlifySiteHost;
use App\Services\Website\Hosts\SiteHost;
use App\Support\GeorgianDates;
use App\Support\GeorgianTranslator;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rules\Password;
use Inertia\DevTools\Http\Authorize;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SmsProvider::class, fn (): SmsProvider => match (config('services.sms.driver')) {
            'ubill' => $this->app->make(UbillSmsProvider::class),
            default => new LogSmsProvider,
        });
        $this->app->bind(UbillSmsProvider::class, fn (): UbillSmsProvider => new UbillSmsProvider(
            config('services.sms.ubill.key'),
            config('services.sms.ubill.brand_id'),
            (bool) config('services.sms.ubill.stop_list'),
            (string) config('services.sms.ubill.base_url'),
        ));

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
        // A word where a record's number belongs is a page that does not exist, not a database error.
        Route::patterns(array_fill_keys(['order', 'product', 'customer', 'conversation', 'promotion'], '[0-9]+'));

        // The Vite dev server is only reachable from this computer: through the dev tunnel, pages use the built assets.
        if ($this->app->environment('local') && ! in_array(request()->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            Vite::useHotFile(storage_path('framework/vite-hot-disabled'));
        }

        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        GeorgianDates::usePlainCarbonNames();

        Password::defaults(fn () => Password::min(8)->max(128)->rules([new NotCommonPassword]));

        $this->registerRateLimiters();
        $this->lockDownDevTools();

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

    /**
     * The named limiters used by routes (throttle:name) and the ceiling every web request runs under.
     *
     * Per-IP keys use $request->ip(), which is proxy-aware: TrustProxies (bootstrap/app.php, TRUSTED_PROXIES) trusts
     * only Caddy's / the tunnel's address and takes the client from X-Forwarded-For. If Cloudflare is ever put in front
     * of Caddy, add its ranges to TRUSTED_PROXIES (and read CF-Connecting-IP) or every visitor shares one address.
     * Signature-verified webhooks sit outside the web group and keep their own generous limits (routes/webhooks.php).
     */
    private function registerRateLimiters(): void
    {
        // Sign-up creates an account and mails a code to any address typed in: capped per IP a minute and a day (and per
        // address, in RegisterController, once the form is valid).
        RateLimiter::for('register', function (Request $request): array {
            $tooMany = fn (Request $request, array $headers) => back()->withErrors([
                'email' => __('Too many attempts. Please try again later.'),
            ])->withHeaders($headers);

            $limits = [
                Limit::perMinute((int) config('throttle.register.per_minute_per_ip'))->by('register-ip:'.$request->ip())->response($tooMany),
                Limit::perDay((int) config('throttle.register.per_day_per_ip'))->by('register-day:'.$request->ip())->response($tooMany),
            ];

            return $limits;
        });

        // The admin console's password step, separate from the owner login: per address, and per address and account.
        RateLimiter::for('admin-login', fn (Request $request): array => [
            Limit::perMinute((int) config('throttle.admin_login.per_minute_per_ip'))->by('admin-login-ip:'.$request->ip()),
            Limit::perMinute((int) config('throttle.admin_login.per_minute_per_ip_and_account'))
                ->by('admin-login-pair:'.sha1(mb_strtolower(trim($request->string('email')->toString())).'|'.$request->ip())),
        ]);

        // The emailed code step: per address, and per address and the account being signed in.
        RateLimiter::for('admin-code', fn (Request $request): array => [
            Limit::perMinute(10)->by('admin-code-ip:'.$request->ip()),
            Limit::perMinute(10)->by('admin-code-pair:'.$request->ip().'|'.(int) data_get($request->session()->get('admin_login.pending'), 'user_id')),
        ]);

        // AI calls cost money: one person's hourly total across every AI feature (each route also has a per-minute limit).
        RateLimiter::for('ai-hourly', fn (Request $request) => Limit::perHour((int) config('throttle.ai_per_hour'))
            ->by('ai-hourly:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Shop website photos (routes/storefront.php): one page asks for dozens at once.
        RateLimiter::for('storefront-images', fn (Request $request): Limit => Limit::perMinute(1200)->by($request->ip()));

        // Everything in the web group: far above normal use and polling (the fastest poll is every 2.5 seconds),
        // and a tighter one for private-channel authorization.
        RateLimiter::for('web-global', function (Request $request): array {
            $who = $request->ip().'|'.($request->user()?->getAuthIdentifier() ?? $request->user('admin')?->getAuthIdentifier() ?? 'guest');
            $limits = [Limit::perMinute((int) config('throttle.web_per_minute'))->by('web:'.$who)];

            if ($request->is('broadcasting/auth')) {
                $limits[] = Limit::perMinute((int) config('throttle.broadcast_auth_per_minute'))->by('broadcast-auth:'.$who);
            }

            return $limits;
        });

        // Through the kernel: the router's own copy of the groups is rebuilt from the kernel's.
        $this->app->make(HttpKernel::class)->appendMiddlewareToGroup('web', 'throttle:web-global');
    }

    /**
     * Inertia's devtools record every page's props (login codes included) and are open to anyone in the local
     * environment, which a dev tunnel makes public. Only a signed-in console admin may read them, and one-time
     * codes and tokens are always redacted.
     */
    private function lockDownDevTools(): void
    {
        $this->app->bind(Authorize::class, AuthorizeInertiaDevTools::class);

        // Boost's log collector takes any POST without a session; keep it to this computer and rate-limited.
        $this->app->booted(function (): void {
            Route::getRoutes()->getByName('boost.browser-logs')?->middleware(['throttle:30,1', LocalHostOnly::class]);
        });

        config(['inertia.devtools.redact.keys' => array_values(array_unique([
            ...(array) config('inertia.devtools.redact.keys', []),
            'code', 'otp', 'token', 'password', 'secret', 'idempotency_key',
        ]))]);
    }
}
