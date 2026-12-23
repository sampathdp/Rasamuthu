"use client";

import type { Map as MapLibreMap } from "maplibre-gl";
import { useEffect, useLayoutEffect, useRef } from "react";

export type BaseMapStyle = "streets" | "light" | "dark";

/** OpenFreeMap: OpenStreetMap data as vector tiles; no key, commercial use allowed, attribution required. */
const STYLE_URL: Record<BaseMapStyle, string> = {
  streets: "https://tiles.openfreemap.org/styles/bright",
  light: "https://tiles.openfreemap.org/styles/positron",
  dark: "https://tiles.openfreemap.org/styles/fiord",
};

/**
 * Background map drawn by MapLibre. It only follows the given view: panning, zooming, lines and
 * markers belong to GpsMap. `onUnavailable` is called when it cannot run (no WebGL, or the style
 * cannot be loaded), so the caller can show plain image tiles instead.
 */
export function BaseMap({ style, center, zoom, width, height, onUnavailable }: { style: BaseMapStyle; center: [number, number]; zoom: number; width: number; height: number; onUnavailable: () => void }) {
  const ref = useRef<HTMLDivElement>(null);
  const map = useRef<MapLibreMap | null>(null);
  const latest = useRef({ center, zoom, onUnavailable });
  useLayoutEffect(() => {
    latest.current = { center, zoom, onUnavailable };
  });

  useEffect(() => {
    let gone = false;
    let created: MapLibreMap | null = null;
    const fail = () => {
      if (!gone) latest.current.onUnavailable();
    };
    // Loaded on demand: only pages that show a map download the library.
    import("maplibre-gl")
      .then(({ Map }) => {
        if (gone || !ref.current) return;
        const { center: [lat, lng], zoom: z } = latest.current;
        // MapLibre counts zoom for 512 px tiles, GpsMap for 256 px tiles: one level apart.
        created = new Map({ container: ref.current, style: STYLE_URL[style], center: [lng, lat], zoom: z - 1, interactive: false, attributionControl: false, fadeDuration: 150 });
        const pending = created;
        // Errors before the style is in place mean there is no map; later ones are single missing tiles.
        pending.on("error", () => {
          if (!pending.getStyle()) fail();
        });
        map.current = pending;
      })
      .catch(fail);
    return () => {
      gone = true;
      map.current = null;
      created?.remove();
    };
  }, [style]);

  // Drawn in the same frame as the overlay, so route and roads never drift apart while moving.
  useLayoutEffect(() => {
    const m = map.current;
    if (!m) return;
    const canvas = m.getContainer();
    if (m.transform.width !== canvas.clientWidth || m.transform.height !== canvas.clientHeight) m.resize();
    m.jumpTo({ center: [center[1], center[0]], zoom: zoom - 1 });
    m.redraw();
  }, [center, zoom, width, height]);

  return <div ref={ref} aria-hidden className="pointer-events-none absolute inset-0 [&_canvas]:absolute [&_canvas]:left-0 [&_canvas]:top-0" />;
}
