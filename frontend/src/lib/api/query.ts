"use client";

import { useCallback, useEffect, useRef, useSyncExternalStore } from "react";

/*
 * Minimal query cache: one entry per key, shared by every component that reads it,
 * refetched when invalidated or when older than STALE_MS on mount.
 * Keys are plain strings; invalidate() matches by prefix ("customers" clears "customers:...").
 */

const STALE_MS = 30_000;

interface Entry<T = unknown> {
  data?: T;
  error?: unknown;
  loading: boolean;
  fetchedAt: number;
  promise?: Promise<void>;
  fetcher?: () => Promise<T>;
  listeners: Set<() => void>;
  snapshot: QueryState<T>;
}

export interface QueryState<T> {
  data: T | undefined;
  error: unknown;
  loading: boolean;
}

const cache = new Map<string, Entry>();
const IDLE: QueryState<never> = { data: undefined, error: undefined, loading: false };

function entry<T>(key: string): Entry<T> {
  let e = cache.get(key) as Entry<T> | undefined;
  if (!e) {
    e = { loading: false, fetchedAt: 0, listeners: new Set(), snapshot: { data: undefined, error: undefined, loading: false } };
    cache.set(key, e as Entry);
  }
  return e;
}

function publish(e: Entry) {
  e.snapshot = { data: e.data, error: e.error, loading: e.loading };
  e.listeners.forEach((l) => l());
}

function load(key: string, force = false): Promise<void> {
  const e = entry(key);
  if (!e.fetcher) return Promise.resolve();
  if (e.promise && !force) return e.promise;
  const fetcher = e.fetcher;
  e.loading = true;
  publish(e);
  const promise = fetcher()
    .then((data) => {
      if (e.promise !== promise) return;
      e.data = data;
      e.error = undefined;
      e.fetchedAt = Date.now();
    })
    .catch((error: unknown) => {
      if (e.promise !== promise) return;
      e.error = error;
      e.fetchedAt = Date.now();
    })
    .finally(() => {
      if (e.promise !== promise) return;
      e.promise = undefined;
      e.loading = false;
      publish(e);
    });
  e.promise = promise;
  return promise;
}

/** Marks matching entries stale and refetches the ones on screen. */
export function invalidate(...prefixes: string[]) {
  for (const [key, e] of cache) {
    if (!prefixes.some((p) => key === p || key.startsWith(p + ":"))) continue;
    e.fetchedAt = 0;
    if (e.listeners.size > 0) void load(key, true);
  }
}

/** Drops every cached response (used on sign-out). */
export function clearQueryCache() {
  cache.clear();
}

export function useQuery<T>(key: string | null, fetcher: () => Promise<T>): QueryState<T> & { refetch: () => Promise<void> } {
  const fetcherRef = useRef(fetcher);
  useEffect(() => {
    fetcherRef.current = fetcher;
  });

  const subscribe = useCallback(
    (onChange: () => void) => {
      if (!key) return () => {};
      const e = entry<T>(key);
      e.listeners.add(onChange);
      return () => {
        e.listeners.delete(onChange);
      };
    },
    [key],
  );
  const getSnapshot = useCallback(() => (key ? (entry<T>(key).snapshot as QueryState<T>) : (IDLE as QueryState<T>)), [key]);
  const state = useSyncExternalStore(subscribe, getSnapshot, () => IDLE as QueryState<T>);

  useEffect(() => {
    if (!key) return;
    const e = entry<T>(key);
    e.fetcher = () => fetcherRef.current();
    if (Date.now() - e.fetchedAt > STALE_MS || (e.data === undefined && e.error === undefined)) void load(key);
  }, [key]);

  const refetch = useCallback(() => (key ? load(key, true) : Promise.resolve()), [key]);
  const pending = key !== null && state.data === undefined && state.error === undefined;
  return { ...state, loading: state.loading || pending, refetch };
}
