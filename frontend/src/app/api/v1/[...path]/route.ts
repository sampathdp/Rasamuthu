import { cookies } from "next/headers";
import { SESSION_COOKIE, backendUrl, errorResponse, isCrossSiteWrite } from "@/lib/server/backend";

/**
 * Forwards /api/v1/* from the browser to the Laravel API, adding the bearer token from the
 * httpOnly session cookie. Only the headers the API needs are passed through in each direction.
 */

const REQUEST_HEADERS = ["content-type", "idempotency-key", "x-request-id"];
const RESPONSE_HEADERS = ["content-type", "content-disposition", "x-request-id", "idempotent-replayed", "retry-after"];

async function forward(request: Request, ctx: RouteContext<"/api/v1/[...path]">) {
  const { path } = await ctx.params;
  if (path.some((segment) => segment === ".." || segment === ".")) {
    return errorResponse(400, "BAD_REQUEST", "Invalid path.");
  }
  if (isCrossSiteWrite(request)) {
    return errorResponse(403, "CROSS_SITE_REQUEST", "This request did not come from the ERP site.");
  }

  const jar = await cookies();
  const token = jar.get(SESSION_COOKIE)?.value;
  if (!token) return errorResponse(401, "UNAUTHENTICATED", "Your session has ended. Sign in again.");

  const url = new URL(request.url);
  const headers = new Headers({ Accept: "application/json", Authorization: `Bearer ${token}` });
  for (const name of REQUEST_HEADERS) {
    const value = request.headers.get(name);
    if (value) headers.set(name, value);
  }

  const hasBody = request.method !== "GET" && request.method !== "HEAD";
  let upstream: Response;
  try {
    upstream = await fetch(backendUrl(path.map(encodeURIComponent).join("/")) + url.search, {
      method: request.method,
      headers,
      body: hasBody ? await request.arrayBuffer() : undefined,
      cache: "no-store",
      redirect: "manual",
    });
  } catch {
    return errorResponse(502, "BACKEND_UNAVAILABLE", "The ERP server is not reachable. Check that the backend is running.");
  }

  if (upstream.status === 401) jar.delete(SESSION_COOKIE);

  const out = new Headers();
  for (const name of RESPONSE_HEADERS) {
    const value = upstream.headers.get(name);
    if (value) out.set(name, value);
  }
  // Passed on as it arrives, so a large export is never held whole in memory here.
  return new Response(upstream.status === 204 ? null : upstream.body, { status: upstream.status, headers: out });
}

export const GET = forward;
export const POST = forward;
export const PUT = forward;
export const PATCH = forward;
export const DELETE = forward;
