import { cookies } from "next/headers";
import { SESSION_COOKIE, backendUrl, errorResponse, isCrossSiteWrite, sessionCookieOptions } from "@/lib/server/backend";

/**
 * Session endpoint for the browser.
 *   POST   sign in: forwards the credentials to Laravel and keeps the token in an httpOnly cookie
 *   GET    current user and permissions (401 when signed out)
 *   DELETE sign out: revokes the token on the server and clears the cookie
 * The token itself is never returned to the page.
 */

async function backendJson(path: string, init: RequestInit & { token?: string }) {
  const headers = new Headers({ Accept: "application/json" });
  if (init.body) headers.set("Content-Type", "application/json");
  if (init.token) headers.set("Authorization", `Bearer ${init.token}`);
  try {
    const res = await fetch(backendUrl(path), { ...init, headers, cache: "no-store" });
    const body = await res.json().catch(() => null);
    return { res, body };
  } catch {
    return null;
  }
}

export async function POST(request: Request) {
  if (isCrossSiteWrite(request)) return errorResponse(403, "CROSS_SITE_REQUEST", "This request did not come from the ERP site.");
  const input = (await request.json().catch(() => null)) as { login?: unknown; password?: unknown } | null;
  if (!input || typeof input.login !== "string" || typeof input.password !== "string") {
    return errorResponse(422, "VALIDATION_FAILED", "Enter your username or email and password.");
  }

  const result = await backendJson("auth/login", {
    method: "POST",
    body: JSON.stringify({ login: input.login, password: input.password, device_name: "web" }),
  });
  if (!result) return errorResponse(502, "BACKEND_UNAVAILABLE", "The ERP server is not reachable. Check that the backend is running.");
  if (!result.res.ok) return Response.json(result.body, { status: result.res.status });

  const data = result.body.data as { access_token: string; expires_at: string | null; user: unknown; permissions: string[] };
  const jar = await cookies();
  jar.set(SESSION_COOKIE, data.access_token, sessionCookieOptions(data.expires_at));

  return Response.json({ data: { user: data.user, permissions: data.permissions, expires_at: data.expires_at } });
}

export async function GET() {
  const jar = await cookies();
  const token = jar.get(SESSION_COOKIE)?.value;
  if (!token) return errorResponse(401, "UNAUTHENTICATED", "Not signed in.");

  const result = await backendJson("auth/me", { method: "GET", token });
  if (!result) return errorResponse(502, "BACKEND_UNAVAILABLE", "The ERP server is not reachable. Check that the backend is running.");
  if (result.res.status === 401) jar.delete(SESSION_COOKIE);
  return Response.json(result.body, { status: result.res.status });
}

export async function DELETE(request: Request) {
  if (isCrossSiteWrite(request)) return errorResponse(403, "CROSS_SITE_REQUEST", "This request did not come from the ERP site.");
  const jar = await cookies();
  const token = jar.get(SESSION_COOKIE)?.value;
  if (token) await backendJson("auth/logout", { method: "POST", token });
  jar.delete(SESSION_COOKIE);
  return new Response(null, { status: 204 });
}
