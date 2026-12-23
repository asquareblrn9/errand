import { Platform } from 'react-native';
import { create } from 'zustand';
import * as SecureStore from 'expo-secure-store';
import { authService } from '../services/authService';
import api, { setSessionExpiredHandler } from '../services/api';
import { unregisterPushNotifications } from '../services/push';
import type { UserData, LoginPayload, RegisterPayload } from '../types/api';

const deviceType = Platform.OS === 'ios' ? 'ios' : 'android';

interface AuthState {
  user: UserData | null; token: string | null; refreshToken: string | null;
  isAuthenticated: boolean; isLoading: boolean; isBiometricEnabled: boolean;
  requiresEmailVerification: boolean; registeredEmail: string | null;
  pending2FATempToken: string | null;
  /** Set when the session couldn't be checked (offline) and no cached user exists. */
  restoreError: string | null;
  login: (payload: LoginPayload) => Promise<{ requires2FA: boolean }>;
  completeLogin2FA: (code: string) => Promise<void>;
  register: (payload: RegisterPayload) => Promise<{ email: string }>;
  googleLogin: (idToken: string) => Promise<{ requires2FA: boolean }>;
  logout: () => Promise<void>;
  loadUser: () => Promise<void>;
  restoreSession: () => Promise<void>;
  enableBiometric: () => Promise<void>;
  disableBiometric: () => Promise<void>;
  setUser: (user: UserData) => void;
  fetchUser: () => Promise<void>;
}

const USER_CACHE_KEY = 'auth_user';

/** Last known user, so an offline launch can open the app instead of the login screen. */
async function cacheUser(user: UserData | null) {
  try {
    if (user) await SecureStore.setItemAsync(USER_CACHE_KEY, JSON.stringify(user));
    else await SecureStore.deleteItemAsync(USER_CACHE_KEY);
  } catch (e) {
    console.warn('Could not cache the signed-in user', e);
  }
}

async function readCachedUser(): Promise<UserData | null> {
  try {
    const raw = await SecureStore.getItemAsync(USER_CACHE_KEY);
    return raw ? (JSON.parse(raw) as UserData) : null;
  } catch {
    return null;
  }
}

function isUnauthorized(err: unknown): boolean {
  return (err as { response?: { status?: number } })?.response?.status === 401;
}

export const useAuthStore = create<AuthState>((set, get) => {
  /** Persist tokens + user and mark the session as signed in. */
  const startSession = async (d: { user?: UserData; token?: string; refresh_token?: string | null }, extra: Partial<AuthState> = {}) => {
    await SecureStore.setItemAsync('auth_token', d.token!);
    if (d.refresh_token) await SecureStore.setItemAsync('refresh_token', d.refresh_token);
    await cacheUser(d.user ?? null);
    set({
      user: d.user!, token: d.token!, refreshToken: d.refresh_token ?? null,
      isAuthenticated: true, requiresEmailVerification: false, pending2FATempToken: null,
      restoreError: null, ...extra,
    });
  };

  /** Local sign-out: forget tokens and the cached user. */
  const clearSession = async () => {
    await SecureStore.deleteItemAsync('auth_token');
    await SecureStore.deleteItemAsync('refresh_token');
    await cacheUser(null);
    set({ user: null, token: null, refreshToken: null, isAuthenticated: false, restoreError: null, pending2FATempToken: null });
  };

  // The API client calls this when the server rejects the refresh token:
  // the session is over, so the layout sends the user to the login screen.
  setSessionExpiredHandler(() => {
    if (get().isAuthenticated || get().token) void clearSession();
  });

  return {
    user: null, token: null, refreshToken: null,
    isAuthenticated: false, isLoading: true, isBiometricEnabled: false,
    requiresEmailVerification: false, registeredEmail: null, pending2FATempToken: null,
    restoreError: null,

    login: async (payload) => {
      const { data } = await authService.login({ ...payload, device_type: deviceType });
      const d = data.data;

      // 2FA challenge — tokens are not issued yet; complete with /auth/login-2fa
      if (d.requires_2fa && d.temp_token) {
        set({ pending2FATempToken: d.temp_token });
        return { requires2FA: true };
      }

      await startSession(d);
      return { requires2FA: false };
    },

    completeLogin2FA: async (code) => {
      const temp = get().pending2FATempToken;
      if (!temp) throw new Error('2FA session expired. Please sign in again.');
      const { data } = await authService.login2FA(temp, code);
      await startSession(data.data);
    },

    register: async (payload) => {
      const { data } = await authService.register({ ...payload, device_type: deviceType });
      const needsVerification = data.data.requires_email_verification ?? false;
      await startSession(data.data, {
        isAuthenticated: !needsVerification,
        requiresEmailVerification: needsVerification,
        registeredEmail: data.data.user!.email,
      });
      return { email: data.data.user!.email };
    },

    googleLogin: async (idToken: string) => {
      const { data } = await authService.googleLogin(idToken);
      // Accounts with 2FA get the same challenge as a password login
      if (data.data.requires_2fa && data.data.temp_token) {
        set({ pending2FATempToken: data.data.temp_token });
        return { requires2FA: true };
      }
      await startSession(data.data);
      return { requires2FA: false };
    },

    logout: async () => {
      // While the session is still valid: stop this phone getting the
      // signed-out user's notifications.
      await unregisterPushNotifications();
      try { await authService.logout(); } catch { /* signed out locally either way */ }
      await clearSession();
      // The next person to sign in on this phone chooses for themselves
      await get().disableBiometric();
    },

    // Refresh the user after a change (2FA, verification). Only a rejected
    // session signs out; a network error keeps the user signed in.
    loadUser: async () => {
      try {
        const { data } = await authService.me();
        await cacheUser(data.data);
        set({ user: data.data, isAuthenticated: true });
      } catch (err) {
        if (isUnauthorized(err)) await clearSession();
        else console.warn('Could not refresh the user; keeping the current one', err);
      }
    },

    restoreSession: async () => {
      set({ isLoading: true, restoreError: null });
      const biometric = (await SecureStore.getItemAsync('biometric_enabled')) === 'true';
      const token = await SecureStore.getItemAsync('auth_token');
      if (!token) { set({ isLoading: false, isBiometricEnabled: biometric }); return; }

      set({ token, refreshToken: await SecureStore.getItemAsync('refresh_token'), isBiometricEnabled: biometric });
      try {
        const { data } = await authService.me();
        await cacheUser(data.data);
        set({ user: data.data, isAuthenticated: true, isLoading: false });
      } catch (err) {
        if (isUnauthorized(err)) {
          // The API client already tried to refresh: the session is really over
          await clearSession();
          set({ isLoading: false });
          return;
        }
        // Offline or server down: keep the tokens. Use the last known user if
        // there is one; otherwise the splash screen offers a retry.
        const cached = await readCachedUser();
        if (cached) set({ user: cached, isAuthenticated: true, isLoading: false });
        else set({ isLoading: false, restoreError: 'Could not reach Olujise. Check your connection and try again.' });
      }
    },

    enableBiometric: async () => {
      set({ isBiometricEnabled: true });
      await SecureStore.setItemAsync('biometric_enabled', 'true');
    },

    disableBiometric: async () => {
      set({ isBiometricEnabled: false });
      await SecureStore.deleteItemAsync('biometric_enabled');
    },

    setUser: (user) => { set({ user }); void cacheUser(user); },

    fetchUser: async () => {
      try {
        const { data } = await api.get('/me');
        await cacheUser(data.data);
        set({ user: data.data, isAuthenticated: true });
      } catch {
        // A rejected session is handled by the API client's expiry handler
      }
    },
  };
});
