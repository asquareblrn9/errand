"use client";

import { create } from "zustand";
import { persist } from "zustand/middleware";
import axios from "axios";
import type { UserData } from "@/types/user";
import api from "@/lib/api";
import { clearSession, hasSessionHint, onSessionCleared, setSession } from "@/lib/session";
import type {
  ApiResponse,
  LoginPayload,
  LoginResponse,
  RegisterPayload,
  RegisterResponse,
} from "@/types/api";

const STORE_KEY = "olujise-auth";
const OLD_STORE_KEY = "errand-boy-auth";

// One-time move from the pre-rename key. Tokens are no longer kept in this
// store (they live in lib/session), so only the profile is carried over.
if (typeof window !== "undefined") {
  try {
    const old = window.localStorage.getItem(OLD_STORE_KEY);
    if (old && !window.localStorage.getItem(STORE_KEY)) {
      const parsed = JSON.parse(old) as { state?: Record<string, unknown>; version?: number };
      const state = parsed.state ?? {};
      window.localStorage.setItem(
        STORE_KEY,
        JSON.stringify({
          state: { user: state.user ?? null, isAuthenticated: state.isAuthenticated ?? false },
          version: parsed.version ?? 0,
        }),
      );
    }
    if (old) window.localStorage.removeItem(OLD_STORE_KEY);
  } catch {
    /* storage unavailable or corrupt: start clean */
  }
}

interface AuthState {
  user: UserData | null;
  isAuthenticated: boolean;
  isLoading: boolean;
  /** Last /me failure that wasn't "signed out" (e.g. offline). */
  loadError: string | null;

  login: (payload: LoginPayload) => Promise<{ requires_2fa: boolean; temp_token: string } | undefined>;
  completeLogin2FA: (tempToken: string, code: string) => Promise<void>;
  register: (payload: RegisterPayload) => Promise<{ email: string } | undefined>;
  googleLogin: (idToken: string) => Promise<{ requires_2fa: boolean; temp_token: string } | undefined>;
  logout: () => Promise<void>;
  fetchUser: () => Promise<void>;
  setUser: (user: UserData) => void;
  clearAuth: () => void;
}

function startSession(data: LoginResponse | RegisterResponse, what: string) {
  if (!data.user || !data.token) {
    throw new Error(`Invalid ${what} response`);
  }
  setSession(data.token, data.refresh_token ?? null);
}

export const useAuthStore = create<AuthState>()(
  persist(
    (set) => ({
      user: null,
      isAuthenticated: false,
      isLoading: false,
      loadError: null,

      login: async (payload: LoginPayload) => {
        set({ isLoading: true });
        try {
          const { data } = await api.post<ApiResponse<LoginResponse>>("/auth/login", payload);

          if (data.data.requires_2fa && data.data.temp_token) {
            set({ isLoading: false });
            return { requires_2fa: true, temp_token: data.data.temp_token };
          }

          startSession(data.data, "login");
          set({ user: data.data.user!, isAuthenticated: true, isLoading: false, loadError: null });
        } catch (error) {
          set({ isLoading: false });
          throw error;
        }
      },

      completeLogin2FA: async (tempToken: string, code: string) => {
        set({ isLoading: true });
        try {
          const { data } = await api.post<ApiResponse<LoginResponse>>("/auth/login-2fa", {
            temp_token: tempToken,
            code,
          });
          startSession(data.data, "2FA");
          set({ user: data.data.user!, isAuthenticated: true, isLoading: false, loadError: null });
        } catch (error) {
          set({ isLoading: false });
          throw error;
        }
      },

      register: async (payload: RegisterPayload) => {
        set({ isLoading: true });
        try {
          const { data } = await api.post<ApiResponse<RegisterResponse>>("/auth/register", payload);
          startSession(data.data, "registration");
          set({
            user: data.data.user,
            // Not fully signed in until the email is verified
            isAuthenticated: !data.data.requires_email_verification,
            isLoading: false,
            loadError: null,
          });
          return { email: data.data.user.email };
        } catch (error) {
          set({ isLoading: false });
          throw error;
        }
      },

      googleLogin: async (idToken: string) => {
        set({ isLoading: true });
        try {
          const { data } = await api.post<ApiResponse<LoginResponse>>("/auth/google", {
            id_token: idToken,
          });
          if (data.data.requires_2fa && data.data.temp_token) {
            set({ isLoading: false });
            return { requires_2fa: true, temp_token: data.data.temp_token };
          }

          startSession(data.data, "Google login");
          set({ user: data.data.user!, isAuthenticated: true, isLoading: false, loadError: null });
        } catch (error) {
          set({ isLoading: false });
          throw error;
        }
      },

      logout: async () => {
        try {
          // Revokes the token server-side and, in cookie mode, the refresh cookie
          await api.post("/auth/logout");
        } catch {
          // Already expired or offline: still sign out locally
        } finally {
          clearSession(); // also resets this store via onSessionCleared
        }
      },

      fetchUser: async () => {
        if (!hasSessionHint()) return;

        set({ isLoading: true });
        try {
          const { data } = await api.get<ApiResponse<UserData>>("/me");
          set({ user: data.data, isAuthenticated: true, isLoading: false, loadError: null });
        } catch (error) {
          const status = axios.isAxiosError(error) ? error.response?.status : undefined;
          if (status === 401) {
            // The API client already tried a refresh; the session is over
            clearSession();
            set({ isLoading: false });
          } else {
            // Offline / server error: keep the session and the cached profile
            set({ isLoading: false, loadError: "We couldn't reach Olujise. Check your connection." });
          }
        }
      },

      setUser: (user: UserData) => set({ user }),
      clearAuth: () => clearSession(),
    }),
    {
      name: STORE_KEY,
      partialize: (state) => ({
        user: state.user,
        isAuthenticated: state.isAuthenticated,
      }),
    },
  ),
);

// Session cleared anywhere (expired refresh, logout, another tab): drop the profile.
onSessionCleared(() => {
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false, loadError: null });
});
