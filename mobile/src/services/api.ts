import axios from 'axios';
import * as SecureStore from 'expo-secure-store';

const BASE_URL =
  process.env.EXPO_PUBLIC_API_URL ||
  "https://errand.nochsolutions.com.ng/api/v1" ||
  "http://0.0.0.0:8000/api/v1";

const api = axios.create({
  baseURL: BASE_URL,
  timeout: 8000,
  headers: { "Content-Type": "application/json", Accept: "application/json" },
});

// Request interceptor — inject token
api.interceptors.request.use(async (config) => {
  const token = await SecureStore.getItemAsync('auth_token');
  if (token && config.headers) config.headers.Authorization = `Bearer ${token}`;
  return config;
});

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
  if (!refreshToken) return null;

  try {
    const { data } = await axios.post(`${BASE_URL}/auth/refresh`, { refresh_token: refreshToken });
    await SecureStore.setItemAsync('auth_token', data.data.token);
    await SecureStore.setItemAsync('refresh_token', data.data.refresh_token);
    return data.data.token as string;
  } catch (e: any) {
    const status = e?.response?.status;
    if (status === 401 || status === 403 || status === 422) {
      await SecureStore.deleteItemAsync('auth_token');
      await SecureStore.deleteItemAsync('refresh_token');
    }
    return null;
  }
}

api.interceptors.response.use(
  (r) => r,
  async (error) => {
    const original = error.config;
    if (error.response?.status !== 401 || !original || original._retried) {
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
