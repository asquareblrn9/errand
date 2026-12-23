<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Verifies Google ID tokens for every client that signs users in:
 * web, Android and iOS each have their own OAuth client ID (the token's "aud").
 */
class GoogleIdTokenVerifier
{
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * The OAuth client IDs whose tokens we accept.
     *
     * @return list<string>
     */
    public function audiences(): array
    {
        $ids = (array) config('services.google.client_ids', []);
        $ids[] = config('services.google.client_id');

        return array_values(array_unique(array_filter(array_map(
            fn ($id) => is_string($id) ? trim($id) : '',
            $ids,
        ))));
    }

    public function isConfigured(): bool
    {
        return $this->audiences() !== [];
    }

    /**
     * Return the verified payload, or null if the token is invalid or was
     * issued to an app that isn't ours.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $idToken): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            // No client ID here: the library would compare "aud" against a single
            // value, so the audience check is done below against every client.
            // Signature, expiry and issuer are still checked by the library.
            $payload = (new \Google_Client)->verifyIdToken($idToken);
        } catch (\Throwable $e) {
            // The library throws for bad tokens and for network failures
            // fetching Google's certificates; tokeninfo settles both.
            Log::info('Google ID token library verification failed; using tokeninfo', ['error' => $e->getMessage()]);
            $payload = $this->verifyViaTokenInfo($idToken);
        }

        return $payload ? $this->checkClaims((array) $payload) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function verifyViaTokenInfo(string $idToken): ?array
    {
        try {
            $response = Http::timeout(5)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $idToken]);
        } catch (\Throwable) {
            return null;
        }

        return $response->successful() ? (array) $response->json() : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function checkClaims(array $payload): ?array
    {
        if (! in_array($payload['aud'] ?? null, $this->audiences(), true)) {
            return null;
        }

        if (! in_array($payload['iss'] ?? null, self::ISSUERS, true)) {
            return null;
        }

        if ((int) ($payload['exp'] ?? 0) < time()) {
            return null;
        }

        if (empty($payload['sub']) || empty($payload['email'])) {
            return null;
        }

        // tokeninfo returns "true"/"false" strings; the library returns booleans
        $payload['email_verified'] = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $payload;
    }
}
