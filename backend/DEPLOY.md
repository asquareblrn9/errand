# Deploying the Olujise API

## Processes

The Docker image runs one of three roles. Pick the role with the container command.

| Role | Command | Instances |
|---|---|---|
| HTTP API | `web` | 1 or more, behind the load balancer |
| Queue worker (Horizon): push, SMS and listeners | `worker` | 1 or more |
| Scheduler: escrow release every minute, withdrawal reconcile every 15 minutes, token prune daily | `scheduler` | **exactly 1** |
| Migrations and preflight | `migrate` | once per release, before the other roles roll out |

You must run the worker and the scheduler. Without the worker, push notifications and new-request alerts are never sent. Without the scheduler, erranders are never paid when the dispute window closes, and withdrawals whose webhook was missed are never settled.

## Release steps

1. Build the image from `backend/`.
2. Run `migrate`. It runs `config:cache`, `migrate --force`, then `app:preflight`.
3. Roll out `web`, `worker` and `scheduler`. Each caches config, routes, events and views on start.
4. Run `php artisan horizon:terminate` on the old worker so it finishes its current jobs before stopping. Docker does this when it replaces the container.

The production environment variables are listed in `.env.production.example`. Set them in the host's secret store. With cached config only real environment variables are read, so don't rely on a `.env` file.

## Provider setup

- **Paystack**
  - Set the webhook URL to `https://<api>/api/v1/payments/webhook/paystack`.
  - Turn off the OTP for transfers (Settings → Preferences). Otherwise withdrawals wait for an OTP and never complete.
- **Flutterwave**
  - Set the webhook URL to `https://<api>/api/v1/payments/webhook/flutterwave`.
  - Set a secret hash in the dashboard and put the same value in `FLUTTERWAVE_SECRET_HASH`.
  - In production, webhooks are **rejected (503)** while either secret is missing.
- **FCM**
  - Create a Firebase service account with the "Firebase Cloud Messaging API Admin" role.
  - Mount its JSON key and point `FCM_CREDENTIALS` at it.
- **Proxies**
  - Behind a load balancer, set `TRUSTED_PROXIES=*`, or list the load balancer's IP ranges.
  - Without this, every client appears to have the same IP. Rate limits then apply to everyone together, and audit logs record the wrong IP.

## Checks

- `php artisan app:preflight`: exits non-zero if required production config is missing.
- `GET /api/health`: liveness check.
- `GET /api/health/detailed`: shows the status of each dependency. In production it doesn't include error details.

## Web app sign-in (cookie mode)

The web app can keep its refresh token in an HttpOnly cookie, where page scripts can't read it.

- **Requirements:** the web app and the API must be on the same site, for example `olujise.ng` and `api.olujise.ng`. Browsers block the cookie across different sites (for example `*.vercel.app` → another domain).
- **Turning it on:** set `NEXT_PUBLIC_AUTH_COOKIE_MODE=true` in the web app's build settings. Set `CORS_ALLOWED_ORIGINS` on the API to the web origin.
- **Existing users:** when they next open the site, their stored session moves to the cookie automatically. They don't need to sign in again.
- **Default (off):** tokens stay in browser storage. Use this until both apps are on the same site.
