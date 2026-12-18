"use client";

/*
 * Browser client for the ERP API. Requests go to the Next.js server (/api/v1/...), which adds
 * the session token and forwards them to Laravel. Errors arrive in the backend's envelope:
 *   { message, error: { code, details? }, request_id }
 */

export type QueryValue = string | number | boolean | null | undefined;
export type Query = Record<string, QueryValue>;

export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    message: string,
    readonly details: Record<string, unknown> = {},
    readonly requestId: string | null = null,
  ) {
    super(message);
    this.name = "ApiError";
  }

  /** Field errors of a VALIDATION_FAILED response, first message per field. */
  get fieldErrors(): Record<string, string> {
    if (this.code !== "VALIDATION_FAILED") return {};
    const out: Record<string, string> = {};
    for (const [field, messages] of Object.entries(this.details)) {
      out[field] = Array.isArray(messages) ? String(messages[0]) : String(messages);
    }
    return out;
  }
}

export function buildPath(path: string, query?: Query): string {
  const clean = path.replace(/^\/+/, "");
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value === undefined || value === null || value === "") continue;
    params.set(key, typeof value === "boolean" ? (value ? "1" : "0") : String(value));
  }
  const qs = params.toString();
  return `/api/v1/${clean}${qs ? `?${qs}` : ""}`;
}

function newIdempotencyKey(): string {
  return typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
}

async function request<T>(method: string, url: string, body?: unknown, idempotencyKey?: string): Promise<T> {
  const headers: Record<string, string> = { Accept: "application/json" };
  const isForm = typeof FormData !== "undefined" && body instanceof FormData;
  if (body !== undefined && !isForm) headers["Content-Type"] = "application/json";
  if (method !== "GET") headers["Idempotency-Key"] = idempotencyKey ?? newIdempotencyKey();

  let res: Response;
  try {
    res = await fetch(url, { method, headers, body: body === undefined ? undefined : isForm ? (body as FormData) : JSON.stringify(body), credentials: "same-origin" });
  } catch {
    throw new ApiError(0, "NETWORK_ERROR", "Could not reach the server. Check your connection and try again.");
  }

  if (res.status === 204) return undefined as T;
  const json = await res.json().catch(() => null);

  if (!res.ok) {
    if (res.status === 401 && typeof window !== "undefined" && window.location.pathname !== "/login") {
      const next = window.location.pathname + window.location.search + window.location.hash;
      // A full page load drops every cached response of the old session.
      // eslint-disable-next-line @next/next/no-location-assign-relative-destination
      window.location.assign(`/login?next=${encodeURIComponent(next)}`);
    }
    throw new ApiError(
      res.status,
      json?.error?.code ?? "SERVER_ERROR",
      json?.message ?? `Request failed (${res.status}).`,
      json?.error?.details ?? {},
      json?.request_id ?? null,
    );
  }
  return json as T;
}

export const api = {
  /** Raw response body (envelope included). */
  get: <T>(path: string, query?: Query) => request<T>("GET", buildPath(path, query)),
  post: <T>(path: string, body?: unknown, idempotencyKey?: string) => request<T>("POST", buildPath(path), body ?? {}, idempotencyKey),
  /** Multipart upload (files). The browser sets the content type and boundary. */
  postForm: <T>(path: string, body: FormData, idempotencyKey?: string) => request<T>("POST", buildPath(path), body, idempotencyKey),
  put: <T>(path: string, body: unknown) => request<T>("PUT", buildPath(path), body),
  patch: <T>(path: string, body: unknown) => request<T>("PATCH", buildPath(path), body),
  del: <T>(path: string) => request<T>("DELETE", buildPath(path)),
};

/** Unwraps `{ data }`. */
export async function data<T>(promise: Promise<{ data: T }>): Promise<T> {
  return (await promise).data;
}

/** Fetches every page of a list endpoint (for reference lists that stay small). */
export async function fetchAll<T>(path: string, query?: Query, perPage = 100, maxPages = 50): Promise<T[]> {
  const rows: T[] = [];
  for (let page = 1; page <= maxPages; page++) {
    const res = await api.get<{ data: T[]; meta?: { last_page?: number } }>(path, { ...query, per_page: perPage, page });
    rows.push(...res.data);
    if (!res.meta?.last_page || page >= res.meta.last_page) break;
  }
  return rows;
}

/** Human message for any thrown error. */
export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) return error.message;
  if (error instanceof Error) return error.message;
  return "Something went wrong.";
}
