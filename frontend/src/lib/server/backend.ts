import "server-only";

/** Name of the httpOnly cookie that carries the Sanctum token. JavaScript in the page never sees it. */
export const SESSION_COOKIE = "erp_session";

/** Base URL of the Laravel API, read on the server only. */
export function backendUrl(path: string): string {
  const base = (process.env.API_BASE_URL ?? "http://127.0.0.1:8010").replace(/\/+$/, "");
  return `${base}/api/v1/${path.replace(/^\/+/, "")}`;
}

export function sessionCookieOptions(expiresAt: string | null) {
  const expires = expiresAt ? new Date(expiresAt) : undefined;
  return {
    httpOnly: true,
    sameSite: "lax" as const,
    secure: process.env.NODE_ENV === "production",
    path: "/",
    ...(expires && !Number.isNaN(expires.getTime()) ? { expires } : {}),
  };
}

/**
 * True when a state-changing request comes from another site. Browsers send `Origin` on every
 * cross-site POST/PUT/PATCH/DELETE, so a mismatch against this site's host means a forged
 * request riding on the session cookie (CSRF). Requests without `Origin` come from non-browser
 * clients, which cannot carry the httpOnly cookie on a victim's behalf.
 */
export function isCrossSiteWrite(request: Request): boolean {
  if (request.method === "GET" || request.method === "HEAD" || request.method === "OPTIONS") return false;
  const origin = request.headers.get("origin");
  if (!origin) return false;
  let originHost: string;
  try {
    originHost = new URL(origin).host;
  } catch {
    return true;
  }
  const host = request.headers.get("x-forwarded-host") ?? request.headers.get("host") ?? new URL(request.url).host;
  return originHost !== host.split(",")[0].trim();
}

/** JSON error in the backend's envelope, for failures that happen in the Next.js layer itself. */
export function errorResponse(status: number, code: string, message: string): Response {
  return Response.json({ message, error: { code }, request_id: null }, { status });
}
