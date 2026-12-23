"use client";

import { useEffect, useRef, useState, useSyncExternalStore } from "react";
import { useRouter, usePathname } from "next/navigation";
import { useAuthStore } from "@/store/authStore";
import { hasSessionHint } from "@/lib/session";
import { Header } from "@/components/layout/Header";
import { Sidebar } from "@/components/layout/Sidebar";
import { PageHeaderProvider } from "@/components/layout/PageHeaderContext";
import { Button } from "@/components/ui/button";
import { Loader2 } from "lucide-react";

const STAFF_ROLES = ["admin", "super_admin"];

// true on the client, false during SSR — without setState in an effect
const subscribeNoop = () => () => {};
function useIsClient() {
  return useSyncExternalStore(subscribeNoop, () => true, () => false);
}

export default function DashboardLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  const router = useRouter();
  const pathname = usePathname();
  const { user, fetchUser, loadError, isLoading } = useAuthStore();
  const isClient = useIsClient();
  const [menuOpen, setMenuOpen] = useState(false);
  const hasFetched = useRef(false);

  const signedIn = isClient && hasSessionHint();
  const isStaff = !!user && (STAFF_ROLES.includes(user.role) || (user.roles ?? []).some((r) => STAFF_ROLES.includes(r)));
  const blockedAdminPage = !!user && pathname.startsWith("/admin") && !isStaff;

  // Fetch a fresh profile once per mount (refreshes stale persisted data)
  useEffect(() => {
    if (signedIn && !hasFetched.current) {
      hasFetched.current = true;
      fetchUser();
    }
  }, [signedIn, fetchUser]);

  // No session: go sign in, then come back here
  useEffect(() => {
    if (isClient && !signedIn) {
      router.replace(`/login?redirect=${encodeURIComponent(pathname)}`);
    }
  }, [isClient, signedIn, router, pathname]);

  // Email not verified yet
  useEffect(() => {
    if (user && !user.email_verified && pathname !== "/verify-email") {
      router.replace(`/verify-email?email=${encodeURIComponent(user.email)}`);
    }
  }, [user, router, pathname]);

  // Admin pages are for staff only (the API enforces this too)
  useEffect(() => {
    if (blockedAdminPage) router.replace("/dashboard");
  }, [blockedAdminPage, router]);

  if (!isClient || !user || blockedAdminPage) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-background">
        <div className="flex flex-col items-center gap-3">
          {loadError && !isLoading ? (
            <>
              <p className="text-sm text-muted-foreground">{loadError}</p>
              <Button variant="outline" onClick={() => fetchUser()}>
                Try again
              </Button>
            </>
          ) : (
            <>
              <Loader2 className="w-8 h-8 animate-spin text-primary" />
              <p className="text-sm text-muted-foreground">Loading your dashboard...</p>
            </>
          )}
        </div>
      </div>
    );
  }

  return (
    <PageHeaderProvider>
      <div className="flex min-h-screen bg-background">
        <Sidebar />
        <div className="flex min-w-0 flex-1 flex-col lg:pl-[252px]">
          <Header onMenuClick={() => setMenuOpen(true)} />
          <main className="min-h-screen flex-1 p-7">
            <div className="mx-auto max-w-[1200px]">{children}</div>
          </main>
        </div>
      </div>

      {/* Mobile drawer */}
      {menuOpen && (
        <div className="fixed inset-0 z-50 lg:hidden">
          <div
            className="absolute inset-0 bg-black/40"
            onClick={() => setMenuOpen(false)}
            aria-hidden
          />
          <Sidebar mobile onNavigate={() => setMenuOpen(false)} />
        </div>
      )}
    </PageHeaderProvider>
  );
}
