import axios from 'axios';
import Constants from 'expo-constants';
import * as SecureStore from 'expo-secure-store';

/**
 * API base URL, including /api/v1. Builds get EXPO_PUBLIC_API_URL from the EAS
 * environment (see eas.json). In development without it, use the machine
 * running Metro on port 8000, which works on simulators and real phones.
 */
function resolveBaseUrl(): string {
  const fromEnv = process.env.EXPO_PUBLIC_API_URL;
  if (fromEnv) return fromEnv.replace(/\/+$/, '');

  if (__DEV__) {
    const host = Constants.expoConfig?.hostUri?.split(':')[0] ?? 'localhost';
    return `http://${host}:8000/api/v1`;
  }

  // A release build without the variable can't work: say so loudly
  console.error('EXPO_PUBLIC_API_URL is not set for this build. Set it with `eas env:set`.');
  return '';
}

export const BASE_URL = resolveBaseUrl();

const api = axios.create({
  baseURL: BASE_URL,
  timeout: 15000,
  headers: { "Content-Type": "application/json", Accept: "application/json" },
});

// Request interceptor — inject token
api.interceptors.request.use(async (config) => {
  const token = await SecureStore.getItemAsync('auth_token');
  if (token && config.headers) config.headers.Authorization = `Bearer ${token}`;
  return config;
});

// Called when the server rejects the refresh token (the store signs out).
let onSessionExpired: (() => void) | null = null;
export function setSessionExpiredHandler(handler: () => void) {
  onSessionExpired = handler;
}

// Requests whose 401 means "wrong credentials", not "access token expired"
const NO_REFRESH = ['/auth/login', '/auth/login-2fa', '/auth/register', '/auth/google', '/auth/refresh'];

// Response interceptor — auto-refresh on 401.
//
// Access tokens expire after ~60 minutes, so several requests often hit 401
// at the same moment. They all wait on ONE refresh call (refresh tokens are
// single-use: a second refresh with the same token is treated as theft and
// signs the user out everywhere), then retry with the new token.
//
// Tokens are only cleared when the server rejects the refresh token; a
// network blip during refresh must not log the user out.
let refreshInFlight: Promise<string | null> | null = null;

async function refreshAccessToken(): Promise<string | null> {
  const refreshToken = await SecureStore.getItemAsync('refresh_token');
  if (!refreshToken) {
    onSessionExpired?.();
    return null;
  }

  try {
    const { data } = await axios.post(
      `${BASE_URL}/auth/refresh`,
      { refresh_token: refreshToken },
      { timeout: 15000, headers: { Accept: 'application/json' } },
    );
    await SecureStore.setItemAsync('auth_token', data.data.token);
    await SecureStore.setItemAsync('refresh_token', data.data.refresh_token);
    return data.data.token as string;
  } catch (e: any) {
    const status = e?.response?.status;
    if (status === 401 || status === 403 || status === 422) {
      await SecureStore.deleteItemAsync('auth_token');
      await SecureStore.deleteItemAsync('refresh_token');
      onSessionExpired?.();
    }
    return null;
  }
}

api.interceptors.response.use(
  (r) => r,
  async (error) => {
    const original = error.config;
    if (
      error.response?.status !== 401 ||
      !original ||
      original._retried ||
      NO_REFRESH.some((path) => original.url?.startsWith(path))
    ) {
      return Promise.reject(error);
    }

    refreshInFlight ??= refreshAccessToken().finally(() => {
      refreshInFlight = null;
    });
    const token = await refreshInFlight;
    if (!token) return Promise.reject(error);

    original._retried = true;
    original.headers = { ...original.headers, Authorization: `Bearer ${token}` };
    return api.request(original);
  },
);

export default api;
