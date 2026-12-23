<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
        $this->configureSanctum();
        $this->configureEvents();
    }

    /**
     * Use our custom UUID-based PersonalAccessToken model.
     */
    private function configureSanctum(): void
    {
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(
            \App\Models\PersonalAccessToken::class
        );
    }

    /**
     * Register event listeners.
     */
    private function configureEvents(): void
    {
        \Illuminate\Support\Facades\Event::listen(
            \App\Events\RequestPosted::class,
            \App\Listeners\NotifyErrandersOfNewRequest::class,
        );
        \Illuminate\Support\Facades\Event::listen(
            \App\Events\BidPlaced::class,
            \App\Listeners\NotifyRequesterOfBid::class,
        );
        \Illuminate\Support\Facades\Event::listen(
            \App\Events\BidAccepted::class,
            \App\Listeners\NotifyErranderBidAccepted::class,
        );
        \Illuminate\Support\Facades\Event::listen(
            \App\Events\DeliveryConfirmed::class,
            \App\Listeners\NotifyOnDeliveryConfirmed::class,
        );
    }

    /**
     * Configure API rate limiting.
     *
     * - 'api': 60 requests/min per authenticated user
     * - 'login', 'login-2fa', 'password-reset', 'register', 'refresh':
     *   per account + per IP (see below)
     * - 'otp': 3 requests/min per user (OTP send/verify; codes also burn
     *   after 5 wrong guesses)
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        // ── Auth endpoints: per account + per IP ─────────────
        // The account limit stops guessing against one user; the generous
        // IP limit only stops floods (carrier NAT puts many users on one IP).
        $account = fn (Request $request, string $field): string => strtolower(trim((string) $request->input($field, '')));

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:' . $account($request, 'login') . '|' . $request->ip()),
            Limit::perHour(20)->by('login-acct:' . $account($request, 'login')),
            Limit::perMinute(60)->by('login-ip:' . $request->ip()),
        ]);

        RateLimiter::for('login-2fa', fn (Request $request) => [
            Limit::perMinute(5)->by('2fa:' . sha1((string) $request->input('temp_token'))),
            Limit::perMinute(60)->by('2fa-ip:' . $request->ip()),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(3)->by('pwreset:' . $account($request, 'email')),
            Limit::perHour(10)->by('pwreset-hr:' . $account($request, 'email')),
            Limit::perMinute(30)->by('pwreset-ip:' . $request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(3)->by('register:' . $account($request, 'email')),
            Limit::perMinute(20)->by('register-ip:' . $request->ip()),
        ]);

        // Refresh is gated by possession of a refresh token; the limits only
        // stop a buggy client from hammering it.
        RateLimiter::for('refresh', fn (Request $request) => [
            Limit::perMinute(10)->by('refresh:' . sha1((string) ($request->input('refresh_token')
                ?: $request->cookies->get((string) config('auth.refresh_cookie.name', 'olujise_refresh'))))),
            Limit::perMinute(120)->by('refresh-ip:' . $request->ip()),
        ]);

        RateLimiter::for('otp', function (Request $request) {
            return Limit::perMinute(3)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        RateLimiter::for('payment', function (Request $request) {
            return Limit::perMinute(5)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        RateLimiter::for('payment_verify', function (Request $request) {
            return Limit::perMinute(30)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        RateLimiter::for('webhook', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });
    }
}
