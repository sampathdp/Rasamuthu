"use client";

import { Minus, Plus, Scan } from "lucide-react";
import { useEffect, useMemo, useRef, useState, type PointerEvent } from "react";
import { cn } from "@/lib/cn";

/*
 * Dependency-free slippy map: OpenStreetMap raster tiles (Web Mercator) with an SVG overlay for
 * GPS paths and representative markers. Only positions passed in are drawn; nothing is
 * interpolated. Customer locations are out of scope and are never drawn here.
 */

const TILE = 256;
const MIN_ZOOM = 3;
const MAX_ZOOM = 19;
const TILE_URL = (z: number, x: number, y: number) => `https://tile.openstreetmap.org/${z}/${x}/${y}.png`;

export interface MapPath {
  points: [number, number][];
  color?: string;
  dashed?: boolean;
  width?: number;
  opacity?: number;
}

export interface MapMarker {
  lat: number;
  lng: number;
  label?: string;
  title?: string;
  color?: string;
  /** Larger marker, drawn on top. */
  emphasis?: boolean;
}

/** Longitude/latitude to world pixel coordinates at zoom z. */
function project(lat: number, lng: number, z: number): [number, number] {
  const scale = TILE * 2 ** z;
  const sin = Math.min(Math.max(Math.sin((lat * Math.PI) / 180), -0.9999), 0.9999);
  return [((lng + 180) / 360) * scale, (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * scale];
}

function fit(all: [number, number][], width: number, height: number): { zoom: number; center: [number, number] } {
  if (all.length === 0) return { zoom: 8, center: [7.8731, 80.7718] }; // Sri Lanka
  const lats = all.map((p) => p[0]);
  const lngs = all.map((p) => p[1]);
  const box = { n: Math.max(...lats), s: Math.min(...lats), e: Math.max(...lngs), w: Math.min(...lngs) };
  const center: [number, number] = [(box.n + box.s) / 2, (box.e + box.w) / 2];
  for (let z = 17; z >= MIN_ZOOM; z--) {
    const [x1, y1] = project(box.n, box.w, z);
    const [x2, y2] = project(box.s, box.e, z);
    if (Math.abs(x2 - x1) <= width - 60 && Math.abs(y2 - y1) <= height - 60) return { zoom: z, center };
  }
  return { zoom: MIN_ZOOM, center };
}

export function GpsMap({
  paths = [],
  markers = [],
  height = 420,
  className,
  emptyLabel = "No GPS points to show.",
}: {
  paths?: MapPath[];
  markers?: MapMarker[];
  height?: number;
  className?: string;
  emptyLabel?: string;
}) {
  const ref = useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(800);
  const allPoints = useMemo(() => [...paths.flatMap((p) => p.points), ...markers.map((m) => [m.lat, m.lng] as [number, number])], [paths, markers]);
  const fitted = useMemo(() => fit(allPoints, width, height), [allPoints, width, height]);
  // A user pan/zoom applies to the data it was made on; new data is fitted again.
  const dataKey = useMemo(() => JSON.stringify(allPoints.length ? [allPoints[0], allPoints[allPoints.length - 1], allPoints.length] : []), [allPoints]);
  const [userView, setUserView] = useState<{ key: string; zoom: number; center: [number, number] } | null>(null);
  const view = userView?.key === dataKey ? userView : null;
  const setView = (v: { zoom: number; center: [number, number] } | null) => setUserView(v === null ? null : { key: dataKey, ...v });
  const drag = useRef<{ x: number; y: number; cx: number; cy: number } | null>(null);


  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const ro = new ResizeObserver(([entry]) => setWidth(Math.max(200, Math.round(entry.contentRect.width))));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);

  const { zoom, center } = view ?? fitted;
  const [cx, cy] = project(center[0], center[1], zoom);
  const originX = cx - width / 2;
  const originY = cy - height / 2;
  const toScreen = (lat: number, lng: number): [number, number] => {
    const [x, y] = project(lat, lng, zoom);
    return [x - originX, y - originY];
  };

  const tiles: { key: string; src: string; left: number; top: number }[] = [];
  const n = 2 ** zoom;
  for (let tx = Math.floor(originX / TILE); tx <= Math.floor((originX + width) / TILE); tx++) {
    for (let ty = Math.floor(originY / TILE); ty <= Math.floor((originY + height) / TILE); ty++) {
      if (ty < 0 || ty >= n) continue;
      const wrapped = ((tx % n) + n) % n;
      tiles.push({ key: `${zoom}/${tx}/${ty}`, src: TILE_URL(zoom, wrapped, ty), left: tx * TILE - originX, top: ty * TILE - originY });
    }
  }

  const unproject = (x: number, y: number, z: number): [number, number] => {
    const scale = TILE * 2 ** z;
    const lng = (x / scale) * 360 - 180;
    const m = Math.PI - (2 * Math.PI * y) / scale;
    return [(180 / Math.PI) * Math.atan(0.5 * (Math.exp(m) - Math.exp(-m))), lng];
  };
  const zoomBy = (delta: number) => {
    const z = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom + delta));
    setView({ zoom: z, center });
  };
  const onPointerDown = (e: PointerEvent<HTMLDivElement>) => {
    if ((e.target as HTMLElement).closest("button")) return;
    e.currentTarget.setPointerCapture(e.pointerId);
    drag.current = { x: e.clientX, y: e.clientY, cx, cy };
  };
  const onPointerMove = (e: PointerEvent<HTMLDivElement>) => {
    const d = drag.current;
    if (!d) return;
    setView({ zoom, center: unproject(d.cx - (e.clientX - d.x), d.cy - (e.clientY - d.y), zoom) });
  };
  const onPointerUp = () => {
    drag.current = null;
  };

  return (
    <div
      ref={ref}
      className={cn("relative select-none overflow-hidden rounded-lg border border-border bg-surface-2 touch-none", className)}
      style={{ height }}
      onPointerDown={onPointerDown}
      onPointerMove={onPointerMove}
      onPointerUp={onPointerUp}
      onPointerCancel={onPointerUp}
      role="img"
      aria-label="Map of uploaded GPS positions"
    >
      {tiles.map((t) => (
        // eslint-disable-next-line @next/next/no-img-element
        <img key={t.key} src={t.src} alt="" draggable={false} className="pointer-events-none absolute max-w-none" style={{ left: t.left, top: t.top, width: TILE, height: TILE }} />
      ))}
      <svg className="pointer-events-none absolute inset-0" width={width} height={height}>
        {paths.map((p, i) =>
          p.points.length > 1 ? (
            <polyline
              key={i}
              points={p.points.map(([la, ln]) => toScreen(la, ln).join(",")).join(" ")}
              fill="none"
              stroke={p.color ?? "#2563eb"}
              strokeWidth={p.width ?? 3.5}
              strokeDasharray={p.dashed ? "6 5" : undefined}
              strokeLinejoin="round"
              strokeLinecap="round"
              opacity={p.opacity ?? 0.85}
            />
          ) : null,
        )}
        {[...markers].sort((a, b) => Number(!!a.emphasis) - Number(!!b.emphasis)).map((m, i) => {
          const [x, y] = toScreen(m.lat, m.lng);
          const r = m.emphasis ? 9 : 6;
          return (
            <g key={i}>
              {m.title && <title>{m.title}</title>}
              <circle cx={x} cy={y} r={r} fill={m.color ?? "#2563eb"} stroke="white" strokeWidth={2.5} />
              {m.label && (
                <text x={x + r + 4} y={y + 4} fontSize={12} fontWeight={600} fill="#111827" stroke="white" strokeWidth={3} paintOrder="stroke">
                  {m.label}
                </text>
              )}
            </g>
          );
        })}
      </svg>
      {allPoints.length === 0 && (
        <div className="absolute inset-0 grid place-items-center">
          <span className="rounded-md bg-surface/90 px-3 py-1.5 text-[13px] text-fg-muted shadow-card">{emptyLabel}</span>
        </div>
      )}
      <div className="absolute right-2 top-2 flex flex-col overflow-hidden rounded-md border border-border bg-surface shadow-card">
        <button type="button" aria-label="Zoom in" onClick={() => zoomBy(1)} className="grid size-8 place-items-center hover:bg-surface-2">
          <Plus className="size-4" />
        </button>
        <button type="button" aria-label="Zoom out" onClick={() => zoomBy(-1)} className="grid size-8 place-items-center border-t border-border hover:bg-surface-2">
          <Minus className="size-4" />
        </button>
        <button type="button" aria-label="Fit to data" onClick={() => setView(null)} className="grid size-8 place-items-center border-t border-border hover:bg-surface-2">
          <Scan className="size-4" />
        </button>
      </div>
      <div className="absolute bottom-0 right-0 bg-surface/85 px-1.5 py-0.5 text-[10px] text-fg-muted">
        ©{" "}
        <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer" className="underline">
          OpenStreetMap
        </a>{" "}
        contributors
      </div>
    </div>
  );
}
