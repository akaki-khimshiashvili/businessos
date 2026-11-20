<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /** @var array<string, array<string, string>> */
    private static array $translations = [];

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $currentShop = app(CurrentShop::class);
        $user = $request->user();
        $shop = $currentShop->get();
        $isOwner = $currentShop->isOwner();

        return [
            ...parent::share($request),
            'app' => [
                'name' => config('app.name'),
                'locale' => app()->getLocale(),
                'locales' => Locale::values(),
            ],
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'locale' => $user->locale,
                    'theme' => $user->theme->value,
                    'emailVerified' => $user->hasVerifiedEmail(),
                ],
            ],
            'shop' => $shop === null ? null : [
                'id' => $shop->id,
                'name' => $shop->name,
                'role' => $currentShop->role()?->value,
            ],
            'can' => [
                'manageShop' => $isOwner,
                'manageTeam' => $isOwner,
                'viewFinancials' => $isOwner,
            ],
            'translations' => fn (): array => $this->translations(app()->getLocale()),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function translations(string $locale): array
    {
        if (! isset(self::$translations[$locale])) {
            $path = lang_path("{$locale}.json");
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
            self::$translations[$locale] = is_array($decoded) ? $decoded : [];
        }

        return self::$translations[$locale];
    }
}
