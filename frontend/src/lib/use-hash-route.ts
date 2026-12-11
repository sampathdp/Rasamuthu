"use client";

/* Minimal hash routing for in-page views (list / new / edit / view) on the
 * GRN and invoice screens. Hash state keeps views linkable and makes the
 * browser Back button work, without dynamic route segments. */

import { useCallback, useSyncExternalStore } from "react";

const EVT = "hashroute";

// Router navigations (e.g. a sidebar link to the same path without a hash)
// use history.pushState, which fires no hashchange — announce those too.
if (typeof window !== "undefined" && !(window as unknown as { __hashRoutePatched?: boolean }).__hashRoutePatched) {
  (window as unknown as { __hashRoutePatched?: boolean }).__hashRoutePatched = true;
  for (const m of ["pushState", "replaceState"] as const) {
    const orig = window.history[m];
    window.history[m] = function (this: History, ...args: Parameters<History["pushState"]>) {
      const r = orig.apply(this, args);
      queueMicrotask(() => window.dispatchEvent(new Event(EVT)));
      return r;
    } as History["pushState"];
  }
}

function subscribe(cb: () => void) {
  window.addEventListener("hashchange", cb);
  window.addEventListener("popstate", cb);
  window.addEventListener(EVT, cb);
  return () => {
    window.removeEventListener("hashchange", cb);
    window.removeEventListener("popstate", cb);
    window.removeEventListener(EVT, cb);
  };
}

const getSnapshot = () => window.location.hash.replace(/^#/, "");
const getServerSnapshot = () => "";

export function useHashRoute(): [string[], (next: string) => void] {
  const hash = useSyncExternalStore(subscribe, getSnapshot, getServerSnapshot);
  const go = useCallback((next: string) => {
    const url = window.location.pathname + window.location.search + (next ? `#${next}` : "");
    window.history.pushState(window.history.state, "", url);
    window.scrollTo({ top: 0 });
  }, []);
  return [hash ? decodeURIComponent(hash).split("/") : [], go];
}
