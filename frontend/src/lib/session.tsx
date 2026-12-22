"use client";

import { createContext, useCallback, useContext, useMemo, type ReactNode } from "react";
import { api } from "@/lib/api/client";
import { clearQueryCache, useQuery } from "@/lib/api/query";
import { clearToken, getToken } from "@/lib/api/token";
import type { User } from "@/lib/api/types";

interface SessionData {
  user: User;
  permissions: string[];
  is_super_administrator: boolean;
}

interface SessionValue {
  user: User | null;
  loading: boolean;
  /** True when the signed-in user holds the permission (super administrators hold all). */
  can: (permission: string) => boolean;
  /** True for super administrators (some accounts and roles only they may change). */
  isSuperAdministrator: boolean;
  signOut: () => Promise<void>;
  refresh: () => Promise<void>;
}

const SessionContext = createContext<SessionValue | null>(null);

async function fetchSession(): Promise<SessionData | null> {
  if (!getToken()) return null;
  return (await api.get<{ data: SessionData }>("auth/me")).data;
}

export function SessionProvider({ children, enabled }: { children: ReactNode; enabled: boolean }) {
  const { data, loading, refetch } = useQuery(enabled ? "session" : null, fetchSession);

  const permissions = useMemo(() => new Set(data?.permissions ?? []), [data]);
  const can = useCallback(
    (permission: string) => Boolean(data?.is_super_administrator) || permissions.has(permission),
    [data, permissions],
  );

  const signOut = useCallback(async () => {
    // Revoke the token on the server; signing out locally must work even if that call fails.
    await api.post("auth/logout").catch(() => undefined);
    clearToken();
    clearQueryCache();
    // A full page load drops every cached response of the old session.
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination
    window.location.assign("/login/");
  }, []);

  const value = useMemo<SessionValue>(
    () => ({ user: data?.user ?? null, loading, can, isSuperAdministrator: Boolean(data?.is_super_administrator), signOut, refresh: refetch }),
    [data, loading, can, signOut, refetch],
  );

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>;
}

export function useSession(): SessionValue {
  const value = useContext(SessionContext);
  if (!value) throw new Error("useSession must be used inside SessionProvider");
  return value;
}
