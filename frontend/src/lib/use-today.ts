"use client";

import { useSyncExternalStore } from "react";
import { todayISO } from "./format";

const noop = () => () => {};

/**
 * Today's date (YYYY-MM-DD) in the browser, or null while pre-rendering on the server, so
 * pages never read the clock during static generation.
 */
export function useToday(): string | null {
  return useSyncExternalStore(noop, todayISO, () => null);
}
