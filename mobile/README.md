# Olujise mobile

Expo SDK 56 app (expo-router). npm is the package manager (`package-lock.json`).

## Local development

```sh
cp .env.example .env      # fill in values; .env is not committed
npm install
npx expo start
```

Without `EXPO_PUBLIC_API_URL`, development builds call the API on the machine
running Metro, port 8000 (`php artisan serve --host 0.0.0.0`).

## Checks

```sh
npm run typecheck
npm run lint
npm test
```

## Build environment (EAS)

Builds read their variables from EAS environments, one per profile in
`eas.json` (`development`, `preview`, `production`). Set them once per
environment:

```sh
eas env:set --name EXPO_PUBLIC_API_URL --value https://api.example.com/api/v1 --environment production --visibility plaintext
eas env:set --name EXPO_PUBLIC_GOOGLE_CLIENT_ID --value <web client id> --environment production --visibility plaintext
eas env:set --name EXPO_PUBLIC_GOOGLE_ANDROID_CLIENT_ID --value <android client id> --environment production --visibility plaintext
eas env:set --name EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID --value <ios client id> --environment production --visibility plaintext
eas env:set --name EXPO_PUBLIC_SENTRY_DSN --value <dsn> --environment production --visibility plaintext
```

`EXPO_PUBLIC_*` values are compiled into the app, so anyone with the app can
read them. Never put secrets there. Restrict the Google Maps key to the app's
package name and bundle ID in Google Cloud.

A release build without `EXPO_PUBLIC_API_URL` logs an error and cannot reach
the API.

## Over-the-air updates

`expo-updates` checks for an update on launch. `runtimeVersion` follows the app
`version` in `app.json`, so an update only reaches builds with the same
version. Bump `version` whenever native code changes (new native module,
permission, plugin), then make a new build.

```sh
eas update --channel production --message "Fix ..."
```

## Push notifications

Android needs `google-services.json` from Firebase in this folder (see
`app.config.js`). iOS push uses the APNs key configured in EAS credentials.
