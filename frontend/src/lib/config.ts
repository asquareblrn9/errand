// Public runtime config. NEXT_PUBLIC_* values are inlined at build time;
// next.config.ts fails the production build when the API URL is missing.

export const API_BASE_URL = (
  process.env.NEXT_PUBLIC_API_BASE_URL || "http://localhost:8000/api/v1"
).replace(/\/+$/, "");

/**
 * Cookie mode: the API keeps the refresh token in an HttpOnly cookie and the
 * access token lives only in memory. Needs the web app and the API on the
 * same site (e.g. olujise.ng + api.olujise.ng). Off = legacy localStorage.
 */
export const AUTH_COOKIE_MODE = process.env.NEXT_PUBLIC_AUTH_COOKIE_MODE === "true";

/** Pages for signed-out users. Shared by the proxy and the API client. */
export const AUTH_PATHS = ["/login", "/register", "/forgot-password", "/reset-password"];

export function isAuthPath(pathname: string): boolean {
  return AUTH_PATHS.some((p) => pathname === p || pathname.startsWith(`${p}/`));
}

/** Only same-origin relative paths are allowed as post-login redirects. */
export function safeRedirectPath(value: string | null | undefined, fallback = "/dashboard"): string {
  if (!value || !value.startsWith("/") || value.startsWith("//") || value.startsWith("/\\")) {
    return fallback;
  }
  return isAuthPath(value.split("?")[0]) ? fallback : value;
}

/** Where to go after signing in: the ?redirect= the proxy set, if safe. */
export function postLoginPath(): string {
  if (typeof window === "undefined") return "/dashboard";
  return safeRedirectPath(new URLSearchParams(window.location.search).get("redirect"));
}
