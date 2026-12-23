import * as Sentry from '@sentry/react-native';
import * as Updates from 'expo-updates';

const dsn = process.env.EXPO_PUBLIC_SENTRY_DSN;

/** Crash and error reporting. Does nothing until EXPO_PUBLIC_SENTRY_DSN is set. */
export function initMonitoring(): void {
  if (!dsn) return;
  Sentry.init({
    dsn,
    enabled: !__DEV__,
    environment: Updates.channel || (__DEV__ ? 'development' : 'production'),
    // No IP addresses, cookies or user details in reports
    sendDefaultPii: false,
    tracesSampleRate: 0.1,
  });
}

export const isMonitoringEnabled = !!dsn;
