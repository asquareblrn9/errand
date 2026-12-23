import { View, Text, ActivityIndicator, StyleSheet, TouchableOpacity } from 'react-native';
import { colors } from '../src/theme/colors';
import { useAuthStore } from '../src/store/authStore';

export default function SplashScreen() {
  const restoreError = useAuthStore((s) => s.restoreError);
  const restoreSession = useAuthStore((s) => s.restoreSession);
  const logout = useAuthStore((s) => s.logout);

  return (
    <View style={styles.container}>
      <Text style={styles.logo}>Olujise</Text>
      {restoreError ? (
        <>
          <Text style={styles.error}>{restoreError}</Text>
          <TouchableOpacity style={styles.retry} onPress={() => restoreSession()}>
            <Text style={styles.retryText}>Try again</Text>
          </TouchableOpacity>
          <TouchableOpacity onPress={() => logout()}>
            <Text style={styles.signOut}>Sign out</Text>
          </TouchableOpacity>
        </>
      ) : (
        <ActivityIndicator size="large" color={colors.white} style={{ marginTop: 24 }} />
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: colors.primary[500], alignItems: 'center', justifyContent: 'center', padding: 24 },
  logo: { fontSize: 32, fontWeight: 'bold', color: colors.white },
  error: { marginTop: 24, color: colors.white, fontSize: 15, textAlign: 'center' },
  retry: { marginTop: 20, backgroundColor: colors.white, borderRadius: 10, paddingVertical: 12, paddingHorizontal: 28 },
  retryText: { color: colors.primary[500], fontWeight: '700', fontSize: 15 },
  signOut: { marginTop: 16, color: colors.white, opacity: 0.85, fontSize: 14 },
});
