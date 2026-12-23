<?php

namespace App\Http\Controllers\Auth\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Cookie transport for refresh tokens (web app).
 *
 * A browser client sends `X-Auth-Transport: cookie`. The refresh token is
 * then set as an HttpOnly cookie, so page scripts can never read it, and
 * left out of the JSON body. Mobile clients don't send the header and keep
 * getting the token in the body.
 *
 * The cookie is SameSite=Lax, so it only works when the web app and the API
 * are on the same site (e.g. olujise.ng and api.olujise.ng).
 */
trait RefreshTokenCookie
{
    protected function refreshCookieName(): string
    {
        return (string) config('auth.refresh_cookie.name', 'olujise_refresh');
    }

    protected function wantsCookieTransport(Request $request): bool
    {
        return strtolower((string) $request->header('X-Auth-Transport')) === 'cookie';
    }

    /** Refresh token from the body, or from the cookie. */
    protected function incomingRefreshToken(Request $request): ?string
    {
        $token = $request->input('refresh_token') ?: $request->cookies->get($this->refreshCookieName());

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * In cookie mode, move data.refresh_token out of the JSON body into an
     * HttpOnly cookie. Otherwise return the response unchanged.
     */
    protected function deliverRefreshToken(Request $request, JsonResponse $response): JsonResponse
    {
        if (! $this->wantsCookieTransport($request)) {
            return $response;
        }

        $payload = $response->getData(true);
        $plain = $payload['data']['refresh_token'] ?? null;
        if (! is_string($plain) || $plain === '') {
            return $response;
        }

        unset($payload['data']['refresh_token']);
        $response->setData($payload);

        return $response->withCookie($this->makeRefreshCookie($plain, 60 * 24 * 30));
    }

    protected function forgetRefreshCookie(JsonResponse $response): JsonResponse
    {
        return $response->withCookie($this->makeRefreshCookie('', -60 * 24));
    }

    private function makeRefreshCookie(string $value, int $minutes): Cookie
    {
        return Cookie::create(
            name: $this->refreshCookieName(),
            value: $value,
            expire: $minutes > 0 ? now()->addMinutes($minutes) : 1,
            path: (string) config('auth.refresh_cookie.path', '/api/v1/auth'),
            domain: config('auth.refresh_cookie.domain'),
            secure: (bool) config('auth.refresh_cookie.secure', true),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }
}
