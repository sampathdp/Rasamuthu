"use client";

import { Download, LogIn, Smartphone } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form";
import { Notice } from "@/components/ui/states";
import { buildPath } from "@/lib/api/client";
import { getToken, setToken } from "@/lib/api/token";
import { mobileReleaseUrl, useLatestMobileRelease } from "@/lib/mobile-release";

/** Only same-site paths are accepted as the post-login destination. */
function safeNext(): string {
  const next = new URLSearchParams(window.location.search).get("next") ?? "/";
  return next.startsWith("/") && !next.startsWith("//") ? next : "/";
}

export function LoginView() {
  const [login, setLogin] = useState("");
  const [password, setPassword] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const app = useLatestMobileRelease().data;

  // Already signed in: go straight to the app.
  useEffect(() => {
    if (getToken()) window.location.replace(safeNext());
  }, []);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (!login.trim() || !password) {
      setError("Enter your username or email and password.");
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const res = await fetch(buildPath("auth/login"), {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ login: login.trim(), password, device_name: "web" }),
      });
      const body = await res.json().catch(() => null);
      if (!res.ok) {
        setError(body?.message ?? "Sign-in failed.");
        setBusy(false);
        return;
      }
      const data = body?.data as { access_token?: string; expires_at?: string | null } | undefined;
      if (!data?.access_token) {
        setError("Sign-in failed.");
        setBusy(false);
        return;
      }
      setToken(data.access_token, data.expires_at ?? null);
      window.location.assign(safeNext());
    } catch {
      setError("Could not reach the server. Check your connection and try again.");
      setBusy(false);
    }
  };

  return (
    <main className="grid min-h-screen place-items-center bg-background px-4 py-10">
      <div className="w-full max-w-[400px]">
        <div className="mb-6 flex items-center gap-3">
          <div className="grid size-10 place-items-center rounded-xl bg-sidebar font-display text-[18px] font-bold text-white">R</div>
          <div className="leading-tight">
            <div className="font-display text-[18px] font-semibold text-fg">Rasamuthu Food</div>
            <div className="text-[13px] text-fg-muted">ERP</div>
          </div>
        </div>
        <form onSubmit={submit} noValidate className="rounded-2xl border border-border bg-surface p-6 shadow-card">
          <h1 className="font-display text-[20px] font-semibold text-fg">Sign in</h1>
          <p className="mt-1 text-[13px] text-fg-muted">Use the account your administrator created for you.</p>
          {error && (
            <div className="mt-4">
              <Notice tone="danger">{error}</Notice>
            </div>
          )}
          <div className="mt-5 space-y-4">
            <Field label="Username or email" required>
              {(p) => <Input {...p} autoComplete="username" autoFocus value={login} onChange={(e) => setLogin(e.target.value)} />}
            </Field>
            <Field label="Password" required>
              {(p) => <Input {...p} type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />}
            </Field>
          </div>
          <Button type="submit" variant="primary" className="mt-6 w-full" loading={busy} icon={LogIn}>
            Sign in
          </Button>
        </form>
        <p className="mt-4 text-center text-[12px] text-fg-subtle">Accounts lock for 15 minutes after 5 failed attempts.</p>
        {app && (
          <a
            href={mobileReleaseUrl(app)}
            download={app.file}
            className="mt-4 flex items-center gap-3 rounded-xl border border-border bg-surface px-4 py-3 text-left shadow-card hover:bg-surface-2"
          >
            <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-accent-soft text-accent">
              <Smartphone className="size-[18px]" aria-hidden />
            </span>
            <span className="min-w-0 flex-1">
              <span className="block text-[13px] font-medium text-fg">Sales representative? Get the Android app</span>
              <span className="block text-[12px] text-fg-muted">Version {app.version} · open this page on the phone and tap to install</span>
            </span>
            <Download className="size-4 shrink-0 text-fg-subtle" aria-hidden />
          </a>
        )}
      </div>
    </main>
  );
}
