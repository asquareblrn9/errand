import { useEffect, useRef, useState } from 'react';
import { AppState, StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import * as LocalAuthentication from 'expo-local-authentication';
import { colors } from '../theme/colors';
import { useAuthStore } from '../store/authStore';

// Back from the background after this long → ask again
const RELOCK_AFTER_MS = 30_000;

/**
 * Covers the app until the user passes Face ID / fingerprint (or the device
 * passcode) when "Biometric unlock" is on. Locks on launch and when the app
 * comes back after RELOCK_AFTER_MS in the background.
 */
export function AppLock() {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const isBiometricEnabled = useAuthStore((s) => s.isBiometricEnabled);
  const enabled = isAuthenticated && isBiometricEnabled;
  const logout = useAuthStore((s) => s.logout);
  const [locked, setLocked] = useState(false);
  const [error, setError] = useState('');
  const backgroundedAt = useRef<number | null>(null);
  const prompting = useRef(false);

  const unlock = async () => {
    if (prompting.current) return;
    prompting.current = true;
    let failed = false;
    try {
      const result = await LocalAuthentication.authenticateAsync({
        promptMessage: 'Unlock Olujise',
        cancelLabel: 'Cancel',
        disableDeviceFallback: false,
      });
      if (result.success) setLocked(false);
      else failed = result.error !== 'user_cancel' && result.error !== 'system_cancel';
    } catch (e) {
      console.warn('Biometric unlock failed', e);
      failed = true;
    } finally {
      prompting.current = false;
    }
    setError(failed ? 'Could not verify it is you. Try again.' : '');
  };

  // Lock when a session opens with the setting already on (app launch).
  // Turning the setting on in Security doesn't lock: the user just proved it's them.
  // (State adjusted during render when isAuthenticated changes, not in an effect.)
  const [prevAuthenticated, setPrevAuthenticated] = useState(isAuthenticated);
  if (prevAuthenticated !== isAuthenticated) {
    setPrevAuthenticated(isAuthenticated);
    setLocked(isAuthenticated && isBiometricEnabled);
  }

  useEffect(() => {
    if (!enabled) return;
    const sub = AppState.addEventListener('change', (state) => {
      if (state === 'background') backgroundedAt.current = Date.now();
      if (state === 'active' && backgroundedAt.current !== null) {
        if (Date.now() - backgroundedAt.current > RELOCK_AFTER_MS) setLocked(true);
        backgroundedAt.current = null;
      }
    });
    return () => sub.remove();
  }, [enabled]);

  // Prompt straight away whenever the lock appears (unlock sets state only after the prompt)
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- unlock() sets state only after the await
    if (locked && enabled && AppState.currentState === 'active') void unlock();
  }, [locked, enabled]);

  if (!enabled || !locked) return null;

  return (
    <View style={styles.overlay}>
      <Text style={styles.logo}>Olujise</Text>
      <Text style={styles.text}>Locked</Text>
      {error ? <Text style={styles.error}>{error}</Text> : null}
      <TouchableOpacity style={styles.button} onPress={unlock}>
        <Text style={styles.buttonText}>Unlock</Text>
      </TouchableOpacity>
      <TouchableOpacity onPress={() => logout()}>
        <Text style={styles.signOut}>Sign out instead</Text>
      </TouchableOpacity>
    </View>
  );
}

const styles = StyleSheet.create({
  overlay: { position: "absolute", top: 0, left: 0, right: 0, bottom: 0, zIndex: 1000, backgroundColor: colors.primary[500], alignItems: 'center', justifyContent: 'center', padding: 24 },
  logo: { fontSize: 32, fontWeight: 'bold', color: colors.white },
  text: { marginTop: 12, color: colors.white, fontSize: 16, opacity: 0.9 },
  error: { marginTop: 16, color: colors.white, fontSize: 14, textAlign: 'center' },
  button: { marginTop: 28, backgroundColor: colors.white, borderRadius: 10, paddingVertical: 12, paddingHorizontal: 36 },
  buttonText: { color: colors.primary[500], fontWeight: '700', fontSize: 15 },
  signOut: { marginTop: 18, color: colors.white, opacity: 0.85, fontSize: 14 },
});
