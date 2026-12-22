"use client";

import { usePathname } from "next/navigation";

/**
 * The current path without a trailing slash ("/reports/sales/", not "/reports/sales"): the static export
 * is built with trailingSlash, so the browser address ends in "/" while links and comparisons do not.
 */
export function usePath(): string {
  const pathname = usePathname();
  return pathname.length > 1 ? pathname.replace(/\/+$/, "") : pathname;
}

/** Path segments of the address: "/reports/sales/revenue/" gives ["reports", "sales", "revenue"]. */
export function usePathSegments(): string[] {
  return usePath().split("/").filter(Boolean);
}
