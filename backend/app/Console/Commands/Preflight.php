<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Checks production configuration before a deploy goes live.
 * Exits non-zero if any hard requirement fails, so it can gate CI/CD.
 *
 *   php artisan app:preflight
 *   php artisan app:preflight --skip-connections   (config only, e.g. in a build step)
 */
class Preflight extends Command
{
    protected $signature = 'app:preflight {--skip-connections : Only check config; don\'t connect to DB/Redis}';

    protected $description = 'Verify production configuration (secrets, debug, proxies, queues, webhooks)';

    private int $failures = 0;

    private int $warnings = 0;

    public function handle(): int
    {
        $prod = app()->isProduction();
        $this->line('Environment: '.app()->environment());

        $this->check('APP_KEY is set', filled(config('app.key')));
        $this->check('APP_DEBUG is off', ! config('app.debug'), hard: $prod);
        $this->check('APP_URL uses https', str_starts_with((string) config('app.url'), 'https://'), hard: $prod);
        $this->check('Database is pgsql', config('database.default') === 'pgsql');
        $this->check('Queue is not sync', config('queue.default') !== 'sync', hard: $prod);
        $this->check('Cache supports locks (redis/database)', in_array(config('cache.default'), ['redis', 'database', 'memcached', 'dynamodb'], true));
        $this->check('Sanctum tokens expire', (int) config('sanctum.expiration') > 0);
        $this->check('TRUSTED_PROXIES is set (needed behind a load balancer)', filled(env('TRUSTED_PROXIES')), hard: false);

        $origins = (array) config('cors.allowed_origins');
        $this->check('CORS origins set and not "*"', $origins !== [] && ! in_array('*', $origins, true), hard: $prod);
        $this->check('CORS has no localhost origin', collect($origins)->every(fn ($o) => ! str_contains($o, 'localhost')), hard: false);

        $this->check('PAYSTACK_SECRET_KEY set', filled(config('services.paystack.secret_key')));
        $this->check('FLUTTERWAVE_SECRET_KEY set', filled(config('services.flutterwave.secret_key')));
        $this->check('FLUTTERWAVE_SECRET_HASH set (webhooks are rejected without it)', filled(config('services.flutterwave.secret_hash')));
        if ($prod) {
            $this->check('Paystack uses a live key', str_starts_with((string) config('services.paystack.secret_key'), 'sk_live_'), hard: false);
            $this->check('Flutterwave uses a live key', ! str_contains((string) config('services.flutterwave.secret_key'), '_TEST'), hard: false);
        }

        $fcm = (string) config('services.fcm.credentials');
        $fcmOk = $fcm !== '' && (str_starts_with(ltrim($fcm), '{') || is_readable($fcm));
        $this->check('FCM_CREDENTIALS set and readable (push notifications)', $fcmOk, hard: false);

        $sms = config('services.sms.provider');
        $this->check("SMS provider '{$sms}' configured", $this->smsConfigured((string) $sms));

        if (! $this->option('skip-connections')) {
            $this->check('Database reachable', $this->attempt(fn () => DB::select('select 1')));
            if (config('cache.default') === 'redis' || config('queue.default') === 'redis') {
                $this->check('Redis reachable', $this->attempt(fn () => Redis::connection()->ping()));
            }
            $this->check('Cache read/write', $this->attempt(function () {
                Cache::put('preflight:probe', 1, 10);

                return Cache::pull('preflight:probe') === 1;
            }));
        }

        $this->newLine();
        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed, {$this->warnings} warning(s).");

            return self::FAILURE;
        }

        $this->info("All required checks passed ({$this->warnings} warning(s)).");

        return self::SUCCESS;
    }

    private function check(string $label, bool $ok, bool $hard = true): void
    {
        if ($ok) {
            $this->line("  <fg=green>✓</> {$label}");

            return;
        }

        if ($hard) {
            $this->failures++;
            $this->line("  <fg=red>✗</> {$label}");
        } else {
            $this->warnings++;
            $this->line("  <fg=yellow>!</> {$label}");
        }
    }

    private function attempt(callable $fn): bool
    {
        try {
            return $fn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function smsConfigured(string $provider): bool
    {
        $c = config("services.sms.{$provider}", []);

        return match ($provider) {
            'smsgate' => filled($c['url'] ?? null) && filled($c['username'] ?? null),
            'termii', 'arkesel' => filled($c['api_key'] ?? null),
            'twilio' => filled($c['account_sid'] ?? null) && filled($c['auth_token'] ?? null),
            'africastalking' => filled($c['username'] ?? null) && filled($c['api_key'] ?? null),
            default => false,
        };
    }
}
