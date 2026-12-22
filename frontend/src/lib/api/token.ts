/*
 * The API token of the signed-in user, kept in this browser's localStorage. The site is a static export
 * served next to the Laravel API, so there is no server in between to hold it in an httpOnly cookie.
 * Every request is still authenticated and authorised by the backend; this only remembers the token.
 */

const TOKEN_KEY = "erp_token";
const listeners = new Set<() => void>();

interface StoredToken {
  token: string;
  expires_at: string | null;
}

function read(): StoredToken | null {
  try {
    const raw = localStorage.getItem(TOKEN_KEY);
    if (!raw) return null;
    const stored = JSON.parse(raw) as StoredToken;
    if (typeof stored.token !== "string" || !stored.token) return null;
    if (stored.expires_at && new Date(stored.expires_at).getTime() <= Date.now()) {
      localStorage.removeItem(TOKEN_KEY);
      return null;
    }
    return stored;
  } catch {
    return null;
  }
}

export function getToken(): string | null {
  if (typeof window === "undefined") return null;
  return read()?.token ?? null;
}

export function setToken(token: string, expiresAt: string | null): void {
  try {
    localStorage.setItem(TOKEN_KEY, JSON.stringify({ token, expires_at: expiresAt } satisfies StoredToken));
  } catch {
    /* storage unavailable: the user will be asked to sign in again */
  }
  listeners.forEach((l) => l());
}

export function clearToken(): void {
  try {
    localStorage.removeItem(TOKEN_KEY);
  } catch {
    /* ignore */
  }
  listeners.forEach((l) => l());
}

/** For useSyncExternalStore: re-render when the token changes here or in another tab. */
export function subscribeToken(onChange: () => void): () => void {
  listeners.add(onChange);
  const onStorage = (e: StorageEvent) => {
    if (e.key === TOKEN_KEY || e.key === null) onChange();
  };
  window.addEventListener("storage", onStorage);
  return () => {
    listeners.delete(onChange);
    window.removeEventListener("storage", onStorage);
  };
}

export const hasToken = (): boolean => getToken() !== null;
