<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

final class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     */
    public const string HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function (): void {
            // Build the sub‑domain pattern using the SESSION_DOMAIN value.
            $domain = '{subdomain}.'.mb_ltrim((string) config('session.domain'), '.');

            Route::domain($domain)
                ->middleware('web')
                ->group(base_path('routes/subdomain.php'));

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            Route::middleware('web')
                ->group(base_path('routes/public.php'));

            Route::middleware('web')
                ->group(base_path('routes/attendee.php'));
        });

    }

    /**
     * Configure the rate limiters for the application.
     */
    private function configureRateLimiting(): void
    {
        foreach (['signup', 'password-reset'] as $action) {
            RateLimiter::for($action, function (Request $request) use ($action): array {
                $email = $action === 'signup' && $request->routeIs('verification.send')
                    ? $request->user()?->email : $request->input('email');
                $recipient = is_string($email) ? mb_strtolower(mb_trim($email)) : '';

                return [
                    Limit::perMinutes(10, $action === 'signup' ? 3 : 5)->by($action.':ip:'.$request->ip()),
                    Limit::perHour(3)->by($action.':recipient:'.hash('sha256', $recipient)),
                    Limit::perHour($action === 'signup' ? 50 : 100)->by($action.':application'),
                ];
            });
        }

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)
            ->by($request->ip()));

        RateLimiter::for('billing', fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->id ?: $request->ip()));

        // Confirming or disabling 2FA checks a six-digit code or a password,
        // so it is guessable and needs its own cap. Keyed by user, not IP:
        // a whole organization can share one address.
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(6)
            ->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('api-key-management', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('venue-decisions', fn (Request $request) => Limit::perMinute(30)
            ->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(30)
            ->by($request->ip()));

        RateLimiter::for('community-access', function (Request $request): array {
            $proof = $request->session()->get(\App\Services\Community\PhoneVerification::SESSION_KEY, []);
            $email = $request->session()->get(\App\Services\Events\PlatformAttendeeVerification::SESSION_KEY, []);
            $address = $proof['phone'] ?? $email['email'] ?? $request->session()->getId();

            return [Limit::perMinute(30)->by('community-proof:'.hash_hmac('sha256', $address, (string) config('app.key'))),
                Limit::perMinute(600)->by('community-ip:'.$request->ip())];
        });

        RateLimiter::for('attendee-profile-read', fn (Request $request) => Limit::perMinute(120)->by($request->ip().':attendee-profile-read'));

        RateLimiter::for('guest-poll-write', fn (Request $request): array => [
            Limit::perMinute(60)->by('guest-poll-session:'.$request->session()->getId()),
            Limit::perMinute(4000)->by('guest-poll-ip:'.$request->ip()),
        ]);

        RateLimiter::for('public-registration', fn (Request $request) => Limit::perMinute(10)
            ->by($request->ip()));

        RateLimiter::for('dues-view', fn (Request $request) => Limit::perMinute(120)
            ->by($request->ip()));

        RateLimiter::for('dues-pay', fn (Request $request) => Limit::perMinute(30)
            ->by($request->ip()));

        RateLimiter::for('settlement-webhooks', fn (Request $request) => Limit::perMinute(120)
            ->by($request->ip()));

        RateLimiter::for('mcp-marketplace', function (Request $request) {
            /** @var \App\Models\TenantApiKey|null $apiKey */
            $apiKey = $request->attributes->get('mcp_partner_api_key');
            if ($apiKey) {
                return Limit::perMinute(300)->by('mcp_partner_'.$apiKey->id);
            }

            return Limit::perMinute(60)->by($request->ip() ?: 'anonymous');
        });
    }
}
