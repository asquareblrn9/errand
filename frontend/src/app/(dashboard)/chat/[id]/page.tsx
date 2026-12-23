"use client";

import { useEffect, useState, useRef } from "react";
import { useParams } from "next/navigation";
import { ArrowLeft, Send } from "lucide-react";
import { Card, CardContent } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { useAuthStore } from "@/store/authStore";
import { useMessages, useSendMessageMutation } from "@/hooks/queries/chat/use-chat";
import { handleApiError } from "@/lib/error-handler";
import Link from "next/link";

const PARAMS = { limit: 50 };

export default function ChatDetailPage() {
  const { id } = useParams<{ id: string }>();
  const { user } = useAuthStore();
  // live: keeps polling while the conversation is open
  const { data: messages = [], isLoading: loading } = useMessages(id, PARAMS, { live: true });
  const sendMessage = useSendMessageMutation(id);
  const [input, setInput] = useState("");
  const sending = sendMessage.isPending;
  const bottomRef = useRef<HTMLDivElement>(null);
  const lastId = messages[messages.length - 1]?.id;

  // Scroll only when a new message arrives, not on every poll
  useEffect(() => { bottomRef.current?.scrollIntoView({ behavior: "smooth" }); }, [lastId]);

  const handleSend = async () => {
    const content = input.trim();
    if (!content || sending) return;
    try {
      await sendMessage.mutateAsync({ content });
      setInput("");
    } catch (err) {
      handleApiError(err, "Message not sent.");
    }
  };

  const handleKeyDown = (e: React.KeyboardEvent) => {
    if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); handleSend(); }
  };

  if (loading) return <Skeleton className="h-96 max-w-2xl" />;

  return (
    <div className="max-w-2xl mx-auto space-y-4">
      <div className="flex items-center gap-3">
        <Link href="/chat"><Button variant="ghost" size="icon"><ArrowLeft className="w-4 h-4" /></Button></Link>
        <h1 className="text-lg font-bold">Chat</h1>
      </div>

      <Card className="h-[60vh] flex flex-col">
        <CardContent className="flex-1 overflow-y-auto p-4 space-y-3">
          {messages.map((msg) => {
            const isMine = msg.sender_id === user?.id;
            return (
              <div key={msg.id} className={`flex ${isMine ? "justify-end" : "justify-start"}`}>
                <div className={`max-w-[75%] rounded-lg px-4 py-2 text-sm ${
                  isMine ? "bg-primary text-primary-foreground" : "bg-muted"
                }`}>
                  {!isMine && <p className="text-xs font-medium mb-1">{msg.sender_name}</p>}
                  <p>{msg.content}</p>
                  <p className={`text-xs mt-1 ${isMine ? "text-primary-foreground/70" : "text-muted-foreground"}`}>
                    {new Date(msg.created_at).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}
                  </p>
                </div>
              </div>
            );
          })}
          <div ref={bottomRef} />
        </CardContent>

        <div className="border-t p-3 flex gap-2">
          <Input value={input} onChange={(e) => setInput(e.target.value)}
            onKeyDown={handleKeyDown} placeholder="Type a message..."
            className="flex-1" />
          <Button onClick={handleSend} disabled={sending || !input.trim()} size="icon">
            <Send className="w-4 h-4" />
          </Button>
        </div>
      </Card>
    </div>
  );
}
