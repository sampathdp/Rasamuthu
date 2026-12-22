"use client";

import { KeyRound } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState, useSyncExternalStore, type ReactNode } from "react";
import { ToastProvider } from "@/components/ui/toast";
import { hasToken, subscribeToken } from "@/lib/api/token";
import { SIDEBAR_KEY } from "@/lib/config";
import { SessionProvider, useSession } from "@/lib/session";
import { usePath } from "@/lib/use-path";
import { Sidebar } from "./sidebar";
import { Topbar } from "./topbar";

const noopSubscribe = () => () => undefined;

export function AppShell({ children }: { children: ReactNode }) {
  const pathname = usePath();
  const hydrated = useSyncExternalStore(noopSubscribe, () => true, () => false);
  const signedIn = useSyncExternalStore(subscribeToken, hasToken, () => false);
  const onLogin = pathname === "/login";

  // The site is static, so there is no server to turn visitors away: without a stored token, go to sign-in.
  // (Every API call is still authenticated by the backend; this is only a navigation convenience.)
  useEffect(() => {
    if (!hydrated || signedIn || onLogin) return;
    const next = window.location.pathname + window.location.search;
    const target = window.location.pathname.replace(/\/+$/, "") === "" ? "/login/" : `/login/?next=${encodeURIComponent(next)}`;
    window.location.replace(target);
  }, [hydrated, signedIn, onLogin]);

  if (onLogin) {
    return <ToastProvider>{children}</ToastProvider>;
  }
  if (!hydrated || !signedIn) return null;
  return (
    <SessionProvider enabled>
      <SignedInShell>{children}</SignedInShell>
    </SessionProvider>
  );
}

function SignedInShell({ children }: { children: ReactNode }) {
  const [collapsed, setCollapsed] = useState(false);
  const [mobileOpen, setMobileOpen] = useState(false);

  useEffect(() => {
    try {
      // eslint-disable-next-line react-hooks/set-state-in-effect -- restore a persisted UI preference after hydration
      setCollapsed(localStorage.getItem(SIDEBAR_KEY) === "collapsed");
    } catch {
      /* ignore */
    }
  }, []);

  useEffect(() => {
    if (!mobileOpen) return;
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setMobileOpen(false);
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [mobileOpen]);

  const toggleCollapsed = () =>
    setCollapsed((c) => {
      try {
        localStorage.setItem(SIDEBAR_KEY, c ? "expanded" : "collapsed");
      } catch {
        /* ignore */
      }
      return !c;
    });

  return (
    <ToastProvider>
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[70] focus:rounded-lg focus:bg-accent focus:px-3 focus:py-2 focus:text-on-accent"
      >
        Skip to content
      </a>
      <div className="flex min-h-screen">
        <Sidebar
          collapsed={collapsed}
          onToggleCollapsed={toggleCollapsed}
          mobileOpen={mobileOpen}
          onCloseMobile={() => setMobileOpen(false)}
        />
        <div className="flex min-w-0 flex-1 flex-col">
          <Topbar onOpenMobile={() => setMobileOpen(true)} />
          <main id="main" className="print-shell-main mx-auto w-full max-w-[1480px] flex-1 px-4 py-5 sm:px-6 lg:py-6">
            <PasswordChangeGate>{children}</PasswordChangeGate>
          </main>
          <footer className="no-print border-t border-border px-6 py-3 text-[12px] text-fg-subtle">
            Rasamuthu Food ERP · CodePlay Studios
          </footer>
        </div>
      </div>
    </ToastProvider>
  );
}

const PROFILE_PATH = "/settings/profile";

/**
 * A user whose password was set by an administrator (new account or reset) is sent to the
 * profile page and sees nothing else until they choose their own. The API refuses every other
 * call with PASSWORD_CHANGE_REQUIRED meanwhile.
 */
function PasswordChangeGate({ children }: { children: ReactNode }) {
  const { user } = useSession();
  const pathname = usePath();
  const router = useRouter();
  const blocked = Boolean(user?.must_change_password) && pathname !== PROFILE_PATH;

  useEffect(() => {
    if (blocked) router.replace(PROFILE_PATH);
  }, [blocked, router]);

  if (!blocked) return children;
  return (
    <div role="alert" className="no-print mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-warning/40 bg-warning-soft px-4 py-3 text-[13px]">
      <KeyRound className="size-4 shrink-0 text-warning" aria-hidden />
      <span className="flex-1">Your password was set by an administrator. Choose your own password before you continue.</span>
      <Link href={PROFILE_PATH} className="font-medium text-accent hover:underline">
        Change password
      </Link>
    </div>
  );
}
