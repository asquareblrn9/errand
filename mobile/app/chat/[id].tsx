import { useCallback, useEffect, useState, useRef } from 'react';
import { View, Text, StyleSheet, FlatList, TextInput, TouchableOpacity, KeyboardAvoidingView, Platform, AppState, ActivityIndicator } from 'react-native';
import { useFocusEffect, useLocalSearchParams } from 'expo-router';
import { colors } from '../../src/theme';
import { chatService } from '../../src/services/chatService';
import { stripHtml } from '../../src/utils/format';
import { useAuthStore } from '../../src/store/authStore';
import type { Message } from '../../src/types/chat';

// New messages show up within this long while the chat is open
const POLL_MS = 4000;

export default function ChatDetailScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const user = useAuthStore((s) => s.user);
  const [messages, setMessages] = useState<Message[]>([]);
  const [input, setInput] = useState('');
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [sending, setSending] = useState(false);
  const [sendError, setSendError] = useState('');
  const flatListRef = useRef<FlatList>(null);
  const lastReadIdRef = useRef<string | null>(null);

  const load = useCallback(async () => {
    if (!id) return;
    try {
      const { data } = await chatService.messages(id);
      const list = data.data as unknown as Message[];
      setMessages(list);
      setLoadError('');
      // Mark read only when something new arrived, not on every poll
      const last = list[list.length - 1];
      if (last && last.id !== lastReadIdRef.current) {
        lastReadIdRef.current = last.id;
        chatService.markRead(id).catch((e) => console.warn('Could not mark chat read', e));
      }
    } catch (e) {
      console.warn('Could not load messages', e);
      setLoadError('Could not load messages. Check your connection.');
    } finally {
      setLoading(false);
    }
  }, [id]);

  // Poll only while this screen is focused and the app is in the foreground
  useFocusEffect(
    useCallback(() => {
      let timer: ReturnType<typeof setInterval> | null = null;
      const start = () => {
        if (timer) return;
        load();
        timer = setInterval(load, POLL_MS);
      };
      const stop = () => {
        if (timer) clearInterval(timer);
        timer = null;
      };
      if (AppState.currentState === 'active') start();
      const sub = AppState.addEventListener('change', (state) => (state === 'active' ? start() : stop()));
      return () => {
        stop();
        sub.remove();
      };
    }, [load]),
  );

  // Scroll to the newest message only when the list grows
  useEffect(() => {
    if (messages.length) flatListRef.current?.scrollToEnd({ animated: true });
  }, [messages.length]);

  const send = async () => {
    const content = input.trim();
    if (!content || sending || !id) return;
    setSending(true);
    setSendError('');
    try {
      await chatService.send(id, content);
      setInput(''); // cleared only once the server has it
      await load();
    } catch (err: any) {
      // Keep the text so the user can retry
      setSendError(err.response?.data?.message ?? 'Message not sent. Check your connection and try again.');
    } finally {
      setSending(false);
    }
  };

  return (
    <KeyboardAvoidingView style={styles.flex} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
      {loading ? (
        <View style={styles.centered}><ActivityIndicator color={colors.primary[500]} /></View>
      ) : (
        <FlatList ref={flatListRef} data={messages} keyExtractor={(m) => m.id} contentContainerStyle={styles.list}
          ListHeaderComponent={loadError ? (
            <TouchableOpacity onPress={load} style={styles.banner}>
              <Text style={styles.bannerText}>{loadError} Tap to retry.</Text>
            </TouchableOpacity>
          ) : null}
          renderItem={({ item }) => {
            const isMine = item.sender_id === user?.id;
            return (
              <View style={[styles.bubble, isMine ? styles.bubbleMine : styles.bubbleTheirs]}>
                {!isMine && <Text style={styles.senderName}>{item.sender_name}</Text>}
                <Text style={[styles.msgText, isMine && styles.msgTextMine]}>{stripHtml(item.content)}</Text>
                <Text style={[styles.msgTime, isMine && styles.msgTimeMine]}>{new Date(item.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</Text>
              </View>
            );
          }}
        />
      )}
      {sendError ? <Text style={styles.sendError}>{sendError}</Text> : null}
      <View style={styles.inputRow}>
        <TextInput style={styles.input} value={input} onChangeText={(t) => { setInput(t.slice(0, 2000)); if (sendError) setSendError(''); }} maxLength={2000} placeholder="Type a message..." placeholderTextColor={colors.neutral[300]} multiline />
        <TouchableOpacity style={[styles.sendBtn, (!input.trim() || sending) && styles.sendDisabled]} onPress={send} disabled={!input.trim() || sending}>
          {sending ? <ActivityIndicator color={colors.white} size="small" /> : <Text style={styles.sendText}>{sendError ? 'Retry' : 'Send'}</Text>}
        </TouchableOpacity>
      </View>
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  banner: { backgroundColor: '#FEE2E2', borderRadius: 8, padding: 10, marginBottom: 8 },
  bannerText: { color: colors.error, fontSize: 13, textAlign: 'center' },
  sendError: { color: colors.error, fontSize: 12, paddingHorizontal: 16, paddingTop: 6 },
  flex: { flex: 1, backgroundColor: colors.neutral[50] },
  list: { padding: 12, gap: 8 },
  bubble: { maxWidth: '80%', padding: 12, borderRadius: 16, marginBottom: 4 },
  bubbleMine: { alignSelf: 'flex-end', backgroundColor: colors.primary[500] },
  bubbleTheirs: { alignSelf: 'flex-start', backgroundColor: colors.white, borderWidth: 1, borderColor: colors.neutral[100] },
  senderName: { fontSize: 12, fontWeight: '600', color: colors.primary[700], marginBottom: 2 },
  msgText: { fontSize: 16, color: colors.neutral[600], lineHeight: 22 },
  msgTextMine: { color: colors.white },
  msgTime: { fontSize: 11, color: colors.neutral[300], alignSelf: 'flex-end', marginTop: 4 },
  msgTimeMine: { color: 'rgba(255,255,255,0.7)' },
  inputRow: { flexDirection: 'row', alignItems: 'flex-end', padding: 12, borderTopWidth: 1, borderTopColor: colors.neutral[100], backgroundColor: colors.white, gap: 8 },
  input: { flex: 1, backgroundColor: colors.neutral[50], borderRadius: 20, paddingHorizontal: 16, paddingVertical: 10, fontSize: 16, maxHeight: 100, color: colors.neutral[600] },
  sendBtn: { backgroundColor: colors.primary[500], borderRadius: 20, paddingHorizontal: 20, paddingVertical: 10 },
  sendDisabled: { opacity: 0.4 },
  sendText: { color: colors.white, fontWeight: '600', fontSize: 14 },
});
