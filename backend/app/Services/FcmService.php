<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * FcmService — push notifications via Firebase Cloud Messaging HTTP v1.
 *
 * (The legacy fcm/send endpoint with a server key was shut down by Google.)
 *
 * Config (config/services.php → fcm):
 *   FCM_CREDENTIALS  path to the Firebase service-account JSON, or the JSON itself
 *   FCM_PROJECT_ID   optional — defaults to project_id inside the credentials
 *
 * Sending is always queued (SendPushNotification), so a slow or failing FCM
 * call never delays an API response or rolls back a DB transaction.
 * Tokens FCM reports as dead are deleted.
 */
class FcmService
{
    /** Android notification channel — the mobile app creates it with this id. */
    public const ANDROID_CHANNEL = 'olujise_requests';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_CACHE_KEY = 'fcm:access_token';

    /** Concurrent HTTP requests per batch (v1 sends one message per token). */
    private const CONCURRENCY = 50;

    public function isConfigured(): bool
    {
        return $this->credentials() !== null && $this->projectId() !== null;
    }

    /**
     * Queue a notification to one user's devices. Dispatched after the
     * surrounding DB transaction commits (if any).
     */
    public function notifyUser(
        string $userId,
        string $title,
        string $body,
        array $data = [],
        string $sound = 'default',
    ): void {
        SendPushNotification::dispatch([$userId], $title, $body, $data, $sound)->afterCommit();
    }

    /**
     * Send to all active erranders. Call from a queued context only
     * (NotifyErrandersOfNewRequest is queued).
     *
     * @return array{success: int, failure: int}
     */
    public function notifyErranders(
        string $title,
        string $body,
        array $data = [],
        string $sound = 'default',
    ): array {
        $tokens = DeviceToken::whereHas('user', function ($q) {
            $q->where('role', 'errander')->where('status', 'active');
        })
            ->active()
            ->pluck('token')
            ->unique()
            ->values()
            ->all();

        return $this->sendToTokens($tokens, $title, $body, $data, $sound);
    }

    /**
     * Send to the active devices of the given users.
     *
     * @param  string[]  $userIds
     * @return array{success: int, failure: int}
     */
    public function sendToUsers(array $userIds, string $title, string $body, array $data = [], string $sound = 'default'): array
    {
        $tokens = DeviceToken::whereIn('user_id', $userIds)
            ->active()
            ->pluck('token')
            ->unique()
            ->values()
            ->all();

        return $this->sendToTokens($tokens, $title, $body, $data, $sound);
    }

    /**
     * Send one message per token through FCM v1.
     *
     * @param  string[]  $tokens
     * @return array{success: int, failure: int}
     */
    public function sendToTokens(array $tokens, string $title, string $body, array $data = [], string $sound = 'default'): array
    {
        if ($tokens === []) {
            return ['success' => 0, 'failure' => 0];
        }

        if (! $this->isConfigured()) {
            Log::warning('FCM not configured (FCM_CREDENTIALS) — push skipped', ['tokens' => count($tokens)]);

            return ['success' => 0, 'failure' => count($tokens)];
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$this->projectId()}/messages:send";
        $accessToken = $this->accessToken();
        $success = 0;
        $failure = 0;
        $dead = [];

        foreach (array_chunk($tokens, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $token) => $pool->as($token)
                    ->withToken($accessToken)
                    ->timeout(10)
                    ->post($url, ['message' => $this->message($token, $title, $body, $data, $sound)]),
                $chunk,
            ));

            foreach ($responses as $token => $response) {
                if ($response instanceof Response && $response->successful()) {
                    $success++;

                    continue;
                }

                $failure++;

                if ($response instanceof Response) {
                    if ($this->isDeadToken($response)) {
                        $dead[] = $token;
                    } elseif ($response->status() === 401) {
                        Cache::forget(self::TOKEN_CACHE_KEY); // expired/revoked OAuth token
                    }

                    if (! $this->isDeadToken($response)) {
                        Log::error('FCM send failed', [
                            'status' => $response->status(),
                            'error' => $response->json('error.status'),
                            'message' => $response->json('error.message'),
                        ]);
                    }
                } else {
                    Log::error('FCM send failed: ' . ($response instanceof \Throwable ? $response->getMessage() : 'no response'));
                }
            }
        }

        if ($dead !== []) {
            DeviceToken::whereIn('token', $dead)->delete();
        }

        Log::info('FCM: notifications sent', [
            'success' => $success,
            'failure' => $failure,
            'removed_tokens' => count($dead),
            'title' => $title,
        ]);

        return ['success' => $success, 'failure' => $failure];
    }

    // ── Internals ────────────────────────────────────────────

    private function message(string $token, string $title, string $body, array $data, string $sound): array
    {
        return [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            // v1 requires every data value to be a string
            'data' => array_map(
                fn ($v) => is_scalar($v) || $v === null ? (string) $v : (string) json_encode($v),
                $data,
            ),
            'android' => [
                'priority' => 'high',
                'notification' => [
                    'channel_id' => self::ANDROID_CHANNEL,
                    'sound' => $sound,
                ],
            ],
            'apns' => [
                'payload' => ['aps' => ['sound' => $sound, 'badge' => 1]],
            ],
        ];
    }

    /** FCM's answer for a token that will never work again. */
    private function isDeadToken(Response $response): bool
    {
        $status = $response->json('error.status');
        $detailCodes = collect($response->json('error.details') ?? [])->pluck('errorCode')->filter()->all();

        return $response->status() === 404
            || $status === 'NOT_FOUND'
            || in_array('UNREGISTERED', $detailCodes, true)
            || ($status === 'INVALID_ARGUMENT' && in_array('INVALID_ARGUMENT', $detailCodes, true)
                && str_contains((string) $response->json('error.message'), 'registration token'));
    }

    /** OAuth access token for FCM, cached until shortly before it expires. */
    private function accessToken(): string
    {
        return Cache::remember(self::TOKEN_CACHE_KEY, now()->addMinutes(50), function (): string {
            $token = (new ServiceAccountCredentials(self::SCOPE, $this->credentials()))->fetchAuthToken();

            if (empty($token['access_token'])) {
                throw new \RuntimeException('FCM: could not obtain an OAuth access token from the service account.');
            }

            return (string) $token['access_token'];
        });
    }

    /** Service-account key as an array, from a file path or inline JSON. */
    private function credentials(): ?array
    {
        $raw = config('services.fcm.credentials');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $json = str_starts_with(ltrim($raw), '{') ? $raw : (is_readable($raw) ? file_get_contents($raw) : null);
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) && isset($decoded['client_email'], $decoded['private_key']) ? $decoded : null;
    }

    private function projectId(): ?string
    {
        $id = config('services.fcm.project_id') ?: ($this->credentials()['project_id'] ?? null);

        return is_string($id) && $id !== '' ? $id : null;
    }
}
