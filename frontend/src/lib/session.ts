// Single owner of the web session's tokens.
//
// Legacy mode: access + refresh tokens in localStorage (shared by tabs).
// Cookie mode: refresh token in an HttpOnly cookie set by the API, access
// token in memory only (a reload refreshes it from the cookie).
//
// In both modes a non-sensitive `olujise_session=1` cookie tells the route
// proxy that the user is probably signed in. It never holds a token.
//
// Refreshes are serialised across tabs (Web Locks): the API rotates refresh
// tokens and treats reuse of an old one as theft, so two tabs refreshing at
// once would sign the user out everywhere.

import axios from "axios";
import { API_BASE_URL, AUTH_COOKIE_MODE } from "@/lib/config";

const ACCESS_KEY = "auth_token";
const REFRESH_KEY = "refresh_token";
const FLAG_COOKIE = "olujise_session";
const LEGACY_COOKIE = "auth_token"; // old cookie that held the raw token
const LOCK_NAME = "olujise-auth-refresh";
const CHANNEL_NAME = "olujise-auth";

let memoryToken: string | null = null;
let inFlight: Promise<string | null> | null = null;
const clearedListeners = new Set<() => void>();

// ── storage helpers (Safari private mode may throw) ────────────

function storageGet(key: string): string | null {
  try {
    return typeof window === "undefined" ? null : window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function storageSet(key: string, value: string) {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    /* unavailable */
  }
}

function storageRemove(key: string) {
  try {
    window.localStorage.removeItem(key);
  } catch {
    /* unavailable */
  }
}

function writeCookie(name: string, value: string, maxAgeSeconds: number) {
  if (typeof document === "undefined") return;
  const secure = window.location.protocol === "https:" ? "; Secure" : "";
  try {
    document.cookie = `${name}=${value}; path=/; max-age=${maxAgeSeconds}; SameSite=Lax${secure}`;
  } catch {
    /* blocked */
  }
}

function readCookie(name: string): string | null {
  if (typeof document === "undefined") return null;
  const match = document.cookie.split("; ").find((c) => c.startsWith(`${name}=`));
  return match ? match.slice(name.length + 1) : null;
}

// ── cross-tab sync ─────────────────────────────────────────────

type SessionMessage = { type: "token"; token: string } | { type: "cleared" };

let channel: BroadcastChannel | null = null;
function getChannel(): BroadcastChannel | null {
  if (channel || typeof window === "undefined" || typeof BroadcastChannel === "undefined") {
    return channel;
  }
  channel = new BroadcastChannel(CHANNEL_NAME);
  channel.onmessage = (event: MessageEvent<SessionMessage>) => {
    if (event.data?.type === "token") {
      memoryToken = event.data.token;
    } else if (event.data?.type === "cleared") {
      clearLocal();
    }
  };
  return channel;
}
if (typeof window !== "undefined") getChannel();

// ── public API ────────────────────────────────────────────────

export function getAccessToken(): string | null {
  if (AUTH_COOKIE_MODE) return memoryToken;
  // localStorage is the source of truth across tabs; memory is the
  // fallback when storage is unavailable.
  return storageGet(ACCESS_KEY) ?? memoryToken;
}

/** True if the user is probably signed in (worth trying the API). */
export function hasSessionHint(): boolean {
  return (
    memoryToken !== null ||
    readCookie(FLAG_COOKIE) === "1" ||
    storageGet(ACCESS_KEY) !== null ||
    storageGet(REFRESH_KEY) !== null
  );
}

/** Store a freshly issued session. refreshToken is absent in cookie mode. */
export function setSession(token: string, refreshToken?: string | null) {
  memoryToken = token;
  if (AUTH_COOKIE_MODE) {
    // Tokens left by the legacy mode must not linger in storage
    storageRemove(ACCESS_KEY);
    storageRemove(REFRESH_KEY);
  } else {
    storageSet(ACCESS_KEY, token);
    if (refreshToken) storageSet(REFRESH_KEY, refreshToken);
  }
  writeCookie(FLAG_COOKIE, "1", 60 * 60 * 24 * 30);
  writeCookie(LEGACY_COOKIE, "", 0);
  getChannel()?.postMessage({ type: "token", token } satisfies SessionMessage);
}

function clearLocal() {
  memoryToken = null;
  storageRemove(ACCESS_KEY);
  storageRemove(REFRESH_KEY);
  writeCookie(FLAG_COOKIE, "", 0);
  writeCookie(LEGACY_COOKIE, "", 0);
  clearedListeners.forEach((cb) => cb());
}

/** Forget the session in this tab and every other open tab. */
export function clearSession() {
  clearLocal();
  getChannel()?.postMessage({ type: "cleared" } satisfies SessionMessage);
}

/** Called whenever the session is cleared (here or in another tab). */
export function onSessionCleared(cb: () => void): () => void {
  clearedListeners.add(cb);
  return () => clearedListeners.delete(cb);
}

/** Headers/credentials every /auth/* call needs in cookie mode. */
export function authTransport(): { headers: Record<string, string>; withCredentials: boolean } {
  return AUTH_COOKIE_MODE
    ? { headers: { "X-Auth-Transport": "cookie" }, withCredentials: true }
    : { headers: {}, withCredentials: false };
}

/**
 * Get a new access token.
 *
 * @param failedToken the token that just got a 401 (null if none). If
 *   another tab already replaced it, that newer token is returned
 *   without calling the API.
 * @returns the new access token, or null if the session is over
 *   (refresh token missing, expired or revoked).
 * @throws on network/server errors: the session may still be fine, so
 *   callers must not sign the user out.
 */
export function refreshSession(failedToken: string | null): Promise<string | null> {
  if (!inFlight) {
    inFlight = withCrossTabLock(() => doRefresh(failedToken)).finally(() => {
      inFlight = null;
    });
  }
  return inFlight;
}

async function withCrossTabLock<T>(fn: () => Promise<T>): Promise<T> {
  const locks = typeof navigator !== "undefined" ? navigator.locks : undefined;
  if (locks?.request) {
    return locks.request(LOCK_NAME, fn);
  }
  return fn();
}

async function doRefresh(failedToken: string | null): Promise<string | null> {
  // Another tab may have refreshed while we waited for the lock
  const current = getAccessToken();
  if (current && current !== failedToken) return current;

  // In cookie mode the cookie carries the refresh token. A refresh token
  // left in storage by the legacy mode is sent once to migrate to a cookie.
  const storedRefresh = storageGet(REFRESH_KEY);
  if (!AUTH_COOKIE_MODE && !storedRefresh) return null;
  if (AUTH_COOKIE_MODE && !storedRefresh && !hasSessionHint()) return null;

  const transport = authTransport();
  try {
    const { data } = await axios.post<{
      data: { token: string; refresh_token?: string };
    }>(
      `${API_BASE_URL}/auth/refresh`,
      storedRefresh ? { refresh_token: storedRefresh } : {},
      {
        headers: { Accept: "application/json", ...transport.headers },
        withCredentials: transport.withCredentials,
        timeout: 15000,
      },
    );
    setSession(data.data.token, data.data.refresh_token);
    return data.data.token;
  } catch (error) {
    const status = axios.isAxiosError(error) ? error.response?.status : undefined;
    if (status === 401 || status === 403 || status === 422) {
      return null;
    }
    throw error;
  }
}
