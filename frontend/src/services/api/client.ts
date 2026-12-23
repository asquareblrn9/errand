import axios, {
  AxiosError,
  type AxiosResponse,
  type InternalAxiosRequestConfig,
} from "axios";
import type { ApiResponse } from "@/types/api/common";
import { API_BASE_URL, AUTH_COOKIE_MODE, isAuthPath } from "@/lib/config";
import {
  authTransport,
  clearSession,
  getAccessToken,
  hasSessionHint,
  refreshSession,
} from "@/lib/session";

// ── Axios Instance ─────────────────────────────────────────
export const apiClient = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    "Content-Type": "application/json",
    Accept: "application/json",
  },
  timeout: 30000,
});

type RetriableConfig = InternalAxiosRequestConfig & { _retried?: boolean };

/** Auth calls that must never trigger a refresh-and-retry. */
const NO_REFRESH = [
  "/auth/login",
  "/auth/login-2fa",
  "/auth/register",
  "/auth/refresh",
  "/auth/google",
  "/auth/forgot-password",
  "/auth/reset-password",
];

function path(url: string | undefined): string {
  if (!url) return "";
  return url.startsWith(API_BASE_URL) ? url.slice(API_BASE_URL.length) : url;
}

function bearerOf(config: InternalAxiosRequestConfig): string | null {
  const header = config.headers?.Authorization;
  return typeof header === "string" && header.startsWith("Bearer ") ? header.slice(7) : null;
}

/** Session is over: clear it everywhere and go to the login page. */
function endSession() {
  clearSession();
  if (typeof window === "undefined") return;
  const { pathname, search } = window.location;
  if (!isAuthPath(pathname)) {
    const redirect = encodeURIComponent(pathname + search);
    window.location.assign(`/login?redirect=${redirect}`);
  }
}

// ── Request Interceptor ────────────────────────────────────
apiClient.interceptors.request.use(async (config: InternalAxiosRequestConfig) => {
  if (typeof window === "undefined") return config;

  const url = path(config.url);
  const isAuthCall = url.startsWith("/auth/");

  if (isAuthCall) {
    // Cookie mode: the API sets/reads the HttpOnly refresh cookie
    const transport = authTransport();
    Object.entries(transport.headers).forEach(([k, v]) => config.headers.set(k, v));
    config.withCredentials = transport.withCredentials;
  }

  let token = getAccessToken();

  // Cookie mode after a reload: no token in memory yet. Get one first
  // instead of sending a request that is bound to 401.
  if (!token && AUTH_COOKIE_MODE && !NO_REFRESH.includes(url) && hasSessionHint()) {
    try {
      token = await refreshSession(null);
    } catch {
      token = null; // network issue: let the request go and fail normally
    }
  }

  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

// ── Response Interceptor ───────────────────────────────────
apiClient.interceptors.response.use(
  (response: AxiosResponse<ApiResponse>) => response,
  async (error: AxiosError<ApiResponse>) => {
    const config = error.config as RetriableConfig | undefined;

    if (
      error.response?.status !== 401 ||
      !config ||
      config._retried ||
      NO_REFRESH.includes(path(config.url))
    ) {
      return Promise.reject(error);
    }

    // One refresh-and-retry per request, never a loop
    config._retried = true;

    let token: string | null;
    try {
      token = await refreshSession(bearerOf(config));
    } catch {
      // Couldn't reach the API to refresh: keep the session, surface the error
      return Promise.reject(error);
    }

    if (!token) {
      endSession();
      return Promise.reject(error);
    }

    config.headers.Authorization = `Bearer ${token}`;
    return apiClient.request(config);
  },
);

// ── Typed Helpers ──────────────────────────────────────────

/** Extract data from a successful API response. */
export function extractData<T>(response: AxiosResponse<ApiResponse<T>>): T {
  return response.data.data;
}

/** Build query string from params, omitting undefined values. */
export function toQueryParams(params: object): string {
  const searchParams = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== "") {
      searchParams.set(key, String(value));
    }
  });
  const qs = searchParams.toString();
  return qs ? `?${qs}` : "";
}

export default apiClient;
