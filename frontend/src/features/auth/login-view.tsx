"use client";

import { LogIn } from "lucide-react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form";
import { Notice } from "@/components/ui/states";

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

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (!login.trim() || !password) {
      setError("Enter your username or email and password.");
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const res = await fetch("/api/session", {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ login: login.trim(), password }),
      });
      const body = await res.json().catch(() => null);
      if (!res.ok) {
        setError(body?.message ?? "Sign-in failed.");
        setBusy(false);
        return;
      }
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
          <div className="grid size-10 place-items-center rounded-xl bg-sidebar font-display text-[18px] font-bold text-white">W</div>
          <div className="leading-tight">
            <div className="font-display text-[18px] font-semibold text-fg">Wellawaya ERP</div>
            <div className="text-[13px] text-fg-muted">Integrated Trading</div>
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
      </div>
    </main>
  );
}
