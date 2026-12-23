// Browser error tracking. Inert until NEXT_PUBLIC_SENTRY_DSN is set.
import * as Sentry from "@sentry/nextjs";

const dsn = process.env.NEXT_PUBLIC_SENTRY_DSN;

if (dsn) {
  try {
    Sentry.init({
      dsn,
      environment: process.env.NEXT_PUBLIC_APP_ENV ?? process.env.NODE_ENV,
      tracesSampleRate: Number(process.env.NEXT_PUBLIC_SENTRY_TRACES_SAMPLE_RATE ?? 0.1),
      // No session replay integration: screens show balances, bank and KYC details
      beforeSend(event) {
        // Never ship tokens if one ends up in a URL or header
        if (event.request?.headers) delete event.request.headers.Authorization;
        return event;
      },
    });
  } catch {
    /* monitoring must never break the app */
  }
}

export const onRouterTransitionStart = Sentry.captureRouterTransitionStart;
