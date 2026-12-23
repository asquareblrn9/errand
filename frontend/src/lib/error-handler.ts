import { toast } from "@/store/toastStore";
import type { AxiosError } from "axios";
import type { ApiErrorResponse } from "@/types/api/common";

// ── User-Friendly Error Messages ───────────────────────────

const ERROR_MESSAGES: Record<number, string> = {
  400: "Invalid request. Please check your input.",
  401: "Session expired. Please sign in again.",
  403: "You don't have permission to perform this action.",
  404: "The requested resource was not found.",
  422: "Validation failed. Please check the form for errors.",
  429: "Too many requests. Please wait a moment.",
  500: "Server error. Please try again later.",
  503: "Service unavailable. Please try again shortly.",
};

// ── Error Handler ──────────────────────────────────────────

/**
 * Show an API error to the user (toast) and return the message.
 *
 * Every failure is shown, not only 5xx: a declined withdrawal, a bid on a
 * closed request or a permission error must not fail silently. 401 is the
 * exception: the API client refreshes the session or sends the user to
 * the login page itself.
 */
export function handleApiError(
  error: unknown,
  fallbackMessage = "Something went wrong. Please try again.",
): string {
  const axiosError = error as AxiosError<ApiErrorResponse>;

  // Network error
  if (!axiosError.response) {
    const message = "Network error. Please check your connection.";
    toast.error("Connection Error", message);
    return message;
  }

  const { status, data } = axiosError.response;
  const firstFieldError = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
  const message =
    (status === 422 && firstFieldError) || data?.message || ERROR_MESSAGES[status] || fallbackMessage;

  if (status === 401) return message;

  const title =
    status >= 500 ? "Server Error" : status === 403 ? "Not allowed" : status === 429 ? "Slow down" : fallbackMessage;
  toast.error(title, message);

  return message;
}

/** Extract validation errors from a 422 response. */
export function getValidationErrors(
  error: unknown,
): Record<string, string> | null {
  const axiosError = error as AxiosError<ApiErrorResponse>;
  if (axiosError.response?.status === 422 && axiosError.response.data?.errors) {
    const flat: Record<string, string> = {};
    for (const [key, messages] of Object.entries(
      axiosError.response.data.errors,
    )) {
      flat[key] = messages[0];
    }
    return flat;
  }
  return null;
}

/** Check if an error is a network/auth error that needs redirect. */
export function isAuthError(error: unknown): boolean {
  const axiosError = error as AxiosError;
  return axiosError.response?.status === 401;
}

/** Pull the API's message out of a thrown error, falling back to a default. */
export function getApiErrorMessage(error: unknown, fallback: string): string {
  const e = error as {
    response?: { data?: { message?: string } };
    message?: string;
  };
  return e?.response?.data?.message || e?.message || fallback;
}
