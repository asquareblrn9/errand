import { Platform } from 'react-native';
import * as Notifications from 'expo-notifications';
import * as SecureStore from 'expo-secure-store';
import { router, type Href } from 'expo-router';
import api from './api';
import { logError } from '../utils/errors';

/**
 * Push notifications (FCM HTTP v1 on the backend).
 *
 * - Android: the native device token from getDevicePushTokenAsync() is an
 *   FCM registration token, which the backend sends to directly.
 * - iOS: getDevicePushTokenAsync() returns an APNs token, which FCM v1 can't
 *   address. iOS push needs the Firebase iOS SDK (FCM token) first, so iOS
 *   devices are not registered yet.
 *
 * Remote push needs a development or production build — it is unavailable
 * in Expo Go on Android (SDK 53+).
 */

/** Must match FcmService::ANDROID_CHANNEL on the backend. */
export const ANDROID_CHANNEL_ID = 'olujise_requests';

const STORED_TOKEN_KEY = 'push_token';

// Show notifications while the app is in the foreground (the default is to
// hide them). Must answer within 3 seconds.
Notifications.setNotificationHandler({
  handleNotification: async () => ({
    shouldShowBanner: true,
    shouldShowList: true,
    shouldPlaySound: true,
    shouldSetBadge: false,
  }),
});

async function sendTokenToServer(token: string): Promise<void> {
  await api.post('/me/device-tokens', { token, device_type: 'android' });
  await SecureStore.setItemAsync(STORED_TOKEN_KEY, token);
}

/**
 * Ask for permission, get the FCM token and register it with the backend.
 * Safe to call on every launch — re-registering also keeps the token active
 * (the backend skips tokens unused for 30 days). Never throws.
 */
export async function registerForPushNotifications(): Promise<void> {
  if (Platform.OS !== 'android') return; // iOS: see note at the top

  try {
    // Android 13+: the channel must exist before a token can be obtained.
    await Notifications.setNotificationChannelAsync(ANDROID_CHANNEL_ID, {
      name: 'Errand updates',
      importance: Notifications.AndroidImportance.HIGH,
      vibrationPattern: [0, 250, 250, 250],
    });

    let { status } = await Notifications.getPermissionsAsync();
    if (status !== 'granted') {
      ({ status } = await Notifications.requestPermissionsAsync());
    }
    if (status !== 'granted') return;

    const deviceToken = await Notifications.getDevicePushTokenAsync();
    if (deviceToken.type !== 'android' || typeof deviceToken.data !== 'string') return;

    await sendTokenToServer(deviceToken.data);
  } catch (e) {
    // Expo Go, emulator without Play services, offline… — push is optional.
    console.warn('Push registration skipped:', e);
  }
}

/**
 * Remove this device's token from the backend. Call BEFORE signing out,
 * while the session is still valid, so the next user of this phone doesn't
 * get the previous user's notifications.
 */
export async function unregisterPushNotifications(): Promise<void> {
  const token = await SecureStore.getItemAsync(STORED_TOKEN_KEY);
  if (!token) return;

  try {
    await api.delete('/me/device-tokens', { data: { token } });
  } catch {
    /* best effort — the backend also reassigns tokens on next sign-in */
  }
  await SecureStore.deleteItemAsync(STORED_TOKEN_KEY);
}

/** Where a tapped notification should take the user. */
function routeFor(data: Record<string, unknown>): Href | null {
  const requestId = typeof data.request_id === 'string' ? data.request_id : null;

  switch (data.type) {
    case 'payment_released':
    case 'withdrawal_returned':
      return '/wallet' as Href;
    default:
      return requestId ? (`/requests/${requestId}` as Href) : null;
  }
}

/**
 * Re-register when FCM rotates the token, and open the right screen when a
 * notification is tapped. Returns a cleanup function.
 */
export function startPushListeners(): () => void {
  const tokenSub = Notifications.addPushTokenListener((token) => {
    if (Platform.OS === 'android' && typeof token.data === 'string') {
      sendTokenToServer(token.data).catch((e) => logError('push token refresh', e));
    }
  });

  const openFrom = (response: Notifications.NotificationResponse | null) => {
    if (!response || response.actionIdentifier !== Notifications.DEFAULT_ACTION_IDENTIFIER) return;
    const target = routeFor((response.notification.request.content.data ?? {}) as Record<string, unknown>);
    if (target) router.push(target);
  };

  const responseSub = Notifications.addNotificationResponseReceivedListener(openFrom);

  // App opened by tapping a notification while it was closed
  Notifications.getLastNotificationResponseAsync()
    .then((response) => {
      openFrom(response);
      return Notifications.clearLastNotificationResponseAsync();
    })
    .catch((e) => logError('launch notification', e));

  return () => {
    tokenSub.remove();
    responseSub.remove();
  };
}
