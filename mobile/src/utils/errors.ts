import { Alert } from 'react-native';

/** The API's message for a failed request, or a fallback. */
export function apiMessage(err: unknown, fallback: string): string {
  const e = err as { response?: { data?: { message?: string } }; message?: string };
  if (e?.response?.data?.message) return e.response.data.message;
  if (!e?.response) return 'No connection to Olujise. Check your internet and try again.';
  return fallback;
}

/** Log a failure that needs no message (background polls, optional extras). */
export function logError(context: string, err: unknown): void {
  console.warn(`[${context}]`, err);
}

let lastLoadAlertAt = 0;

/**
 * A screen's data failed to load: log it and tell the user, at most once
 * every 10 s so polling and pull-to-refresh can't stack alerts.
 */
export function loadFailed(what: string, err: unknown): void {
  logError(`load ${what}`, err);
  const now = Date.now();
  if (now - lastLoadAlertAt < 10_000) return;
  lastLoadAlertAt = now;
  Alert.alert(`Couldn't load ${what}`, `${apiMessage(err, 'Something went wrong.')} Pull down to retry.`);
}
