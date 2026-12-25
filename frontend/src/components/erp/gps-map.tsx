"use client";

import { Expand, LocateFixed, Minus, Plus, Shrink, X } from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState, type KeyboardEvent, type PointerEvent } from "react";
import { cn } from "@/lib/cn";
import { BaseMap, type BaseMapStyle } from "./base-map";

/*
 * Web Mercator map: a vector background (BaseMap) with an SVG overlay for GPS paths and
 * representative or customer markers. Only positions passed in are drawn.
 *
 * Without WebGL the background falls back to OpenStreetMap image tiles. Zoom is fractional there
 * too: tiles of the nearest whole zoom level are scaled.
 */

const TILE = 256;
const MIN_ZOOM = 3;
const MAX_ZOOM = 19;
const TILE_URL = (z: number, x: number, y: number) => `https://tile.openstreetmap.org/${z}/${x}/${y}.png`;
/** Pointer travel below this many pixels is a click, not a drag. */
const CLICK_SLOP = 5;
const MINOR_SPACING = 14;
const STYLES: { id: BaseMapStyle; label: string }[] = [
  { id: "streets", label: "Streets" },
  { id: "light", label: "Light" },
  { id: "dark", label: "Dark" },
];

type LatLng = [number, number];
type XY = [number, number];
interface View {
  zoom: number;
  center: LatLng;
}

export interface MapPath {
  points: LatLng[];
  color?: string;
  /** Outline colour of the line. */
  casing?: string;
  dashed?: boolean;
  width?: number;
  opacity?: number;
  /** Small arrows along the line in the direction of its points. */
  arrows?: boolean;
  /** Shown when the line is hovered or clicked. */
  title?: string;
  details?: string[];
}

export interface MapMarker {
  lat: number;
  lng: number;
  label?: string;
  title?: string;
  details?: string[];
  color?: string;
  /** Larger marker, drawn on top. */
  emphasis?: boolean;
  /** Drawn as a map pin whose tip is the position. */
  pin?: boolean;
  /** Small dot; dots that would overlap at the current zoom are left out. */
  minor?: boolean;
  onSelect?: () => void;
}

/** Longitude/latitude to world pixel coordinates at zoom z. */
function project(lat: number, lng: number, z: number): XY {
  const scale = TILE * 2 ** z;
  const sin = Math.min(Math.max(Math.sin((lat * Math.PI) / 180), -0.9999), 0.9999);
  return [((lng + 180) / 360) * scale, (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * scale];
}

function unproject(x: number, y: number, z: number): LatLng {
  const scale = TILE * 2 ** z;
  const m = Math.PI - (2 * Math.PI * y) / scale;
  return [(180 / Math.PI) * Math.atan(0.5 * (Math.exp(m) - Math.exp(-m))), (x / scale) * 360 - 180];
}

function fit(all: LatLng[], width: number, height: number): View {
  if (all.length === 0) return { zoom: 8, center: [7.8731, 80.7718] }; // Sri Lanka
  let [s, w] = all[0];
  let [n, e] = all[0];
  for (const [lat, lng] of all) {
    s = Math.min(s, lat);
    n = Math.max(n, lat);
    w = Math.min(w, lng);
    e = Math.max(e, lng);
  }
  const center: LatLng = [(n + s) / 2, (e + w) / 2];
  for (let z = 17; z >= MIN_ZOOM; z--) {
    const [x1, y1] = project(n, w, z);
    const [x2, y2] = project(s, e, z);
    if (Math.abs(x2 - x1) <= width - 80 && Math.abs(y2 - y1) <= height - 80) return { zoom: z, center };
  }
  return { zoom: MIN_ZOOM, center };
}

/** Zooms so that the position under (px, py), measured from the map's centre, stays where it is. */
function zoomAround(v: View, zoom: number, px: number, py: number): View {
  const z = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom));
  const [cx, cy] = project(v.center[0], v.center[1], v.zoom);
  const k = 2 ** (z - v.zoom);
  return { zoom: z, center: unproject((cx + px) * k - px, (cy + py) * k - py, z) };
}

function pan(v: View, dx: number, dy: number): View {
  const [cx, cy] = project(v.center[0], v.center[1], v.zoom);
  return { zoom: v.zoom, center: unproject(cx - dx, cy - dy, v.zoom) };
}

function distanceToLine(x: number, y: number, line: XY[]): number {
  let best = Infinity;
  for (let i = 1; i < line.length; i++) {
    const [ax, ay] = line[i - 1];
    const [dx, dy] = [line[i][0] - ax, line[i][1] - ay];
    const len2 = dx * dx + dy * dy;
    const t = len2 === 0 ? 0 : Math.min(1, Math.max(0, ((x - ax) * dx + (y - ay) * dy) / len2));
    best = Math.min(best, Math.hypot(ax + t * dx - x, ay + t * dy - y));
  }
  return best;
}

/** Arrow positions every `step` pixels along a line, limited to the visible area. */
function arrowsAlong(line: XY[], width: number, height: number, step = 90): { x: number; y: number; angle: number }[] {
  const out: { x: number; y: number; angle: number }[] = [];
  let next = step / 2;
  let walked = 0;
  for (let i = 1; i < line.length; i++) {
    const [ax, ay] = line[i - 1];
    const [bx, by] = line[i];
    const len = Math.hypot(bx - ax, by - ay);
    const visible = Math.max(ax, bx) >= 0 && Math.min(ax, bx) <= width && Math.max(ay, by) >= 0 && Math.min(ay, by) <= height;
    if (!visible) {
      if (walked + len >= next) next += Math.ceil((walked + len - next) / step) * step;
    } else {
      for (; next <= walked + len && len > 0; next += step) {
        const t = (next - walked) / len;
        out.push({ x: ax + t * (bx - ax), y: ay + t * (by - ay), angle: (Math.atan2(by - ay, bx - ax) * 180) / Math.PI });
      }
    }
    walked += len;
  }
  return out;
}

interface Info {
  /** Geographic anchor, so an open popup stays on its place while the map moves. */
  at: LatLng;
  title?: string;
  details?: string[];
}

export function GpsMap({
  paths = [],
  markers = [],
  height = 420,
  className,
  emptyLabel = "No GPS points to show.",
  label = "Map of uploaded GPS positions",
  fitTo,
  fitKey,
}: {
  paths?: MapPath[];
  markers?: MapMarker[];
  height?: number;
  className?: string;
  emptyLabel?: string;
  /** What the map shows, for screen readers. */
  label?: string;
  /** Positions the default view must contain. Default: everything drawn. */
  fitTo?: LatLng[];
  /** The user's pan and zoom are kept until this changes. Default: derived from the positions. */
  fitKey?: string;
}) {
  const ref = useRef<HTMLDivElement>(null);
  const [size, setSize] = useState({ width: 800, height });
  const { width } = size;
  const h = size.height;
  const drawn = useMemo(() => [...paths.flatMap((p) => p.points), ...markers.map((m) => [m.lat, m.lng] as LatLng)], [paths, markers]);
  const fitPoints = fitTo ?? drawn;
  const fitted = useMemo(() => fit(fitPoints, width, h), [fitPoints, width, h]);
  // A user pan/zoom applies to the data it was made on; new data is fitted again.
  const dataKey = useMemo(() => fitKey ?? JSON.stringify(fitPoints.length ? [fitPoints[0], fitPoints[fitPoints.length - 1], fitPoints.length] : []), [fitKey, fitPoints]);
  const [userView, setUserView] = useState<({ key: string } & View) | null>(null);
  const view: View = userView?.key === dataKey ? userView : fitted;
  const updateView = useCallback(
    (change: (v: View) => View) => setUserView((u) => ({ key: dataKey, ...change(u?.key === dataKey ? u : fitted) })),
    [dataKey, fitted],
  );

  const [hover, setHover] = useState<Info | null>(null);
  const [pinnedInfo, setPinned] = useState<({ key: string } & Info) | null>(null);
  const pinned = pinnedInfo?.key === dataKey ? pinnedInfo : null;
  const [dragging, setDragging] = useState(false);
  const [fullscreen, setFullscreen] = useState(false);
  const [style, setStyle] = useState<BaseMapStyle>("streets");
  const [rasterOnly, setRasterOnly] = useState(false);
  const pointers = useRef(new Map<number, XY>());
  const travel = useRef(0);

  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const ro = new ResizeObserver(([entry]) => setSize({ width: Math.max(200, Math.round(entry.contentRect.width)), height: Math.max(150, Math.round(entry.contentRect.height)) }));
    ro.observe(el);
    const onFullscreen = () => setFullscreen(document.fullscreenElement === el);
    document.addEventListener("fullscreenchange", onFullscreen);
    return () => {
      ro.disconnect();
      document.removeEventListener("fullscreenchange", onFullscreen);
    };
  }, []);

  // React's wheel listener is passive; preventing the page from scrolling needs a native one.
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const onWheel = (e: WheelEvent) => {
      e.preventDefault();
      const r = el.getBoundingClientRect();
      const pixels = e.deltaY * (e.deltaMode === 1 ? 33 : e.deltaMode === 2 ? 300 : 1);
      const delta = Math.max(-1, Math.min(1, -pixels / (e.ctrlKey ? 80 : 240)));
      updateView((v) => zoomAround(v, v.zoom + delta, e.clientX - r.left - r.width / 2, e.clientY - r.top - r.height / 2));
    };
    el.addEventListener("wheel", onWheel, { passive: false });
    return () => el.removeEventListener("wheel", onWheel);
  }, [updateView]);

  const { zoom, center } = view;
  const [cx, cy] = project(center[0], center[1], zoom);
  const originX = cx - width / 2;
  const originY = cy - h / 2;
  const toScreen = (lat: number, lng: number): XY => {
    const [x, y] = project(lat, lng, zoom);
    return [x - originX, y - originY];
  };

  const tileZoom = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.round(zoom)));
  const tileSize = TILE * 2 ** (zoom - tileZoom);
  const tiles: { key: string; src: string; left: number; top: number }[] = [];
  const n = 2 ** tileZoom;
  for (let tx = Math.floor(originX / tileSize); rasterOnly && tx <= Math.floor((originX + width) / tileSize); tx++) {
    for (let ty = Math.floor(originY / tileSize); ty <= Math.floor((originY + h) / tileSize); ty++) {
      if (ty < 0 || ty >= n) continue;
      tiles.push({ key: `${tileZoom}/${tx}/${ty}`, src: TILE_URL(tileZoom, ((tx % n) + n) % n, ty), left: tx * tileSize - originX, top: ty * tileSize - originY });
    }
  }

  const lines = paths.filter((p) => p.points.length > 1).map((p) => ({ path: p, xy: p.points.map(([la, ln]) => toScreen(la, ln)) }));
  const placed = new Set<string>();
  const dots = markers
    .map((marker) => ({ marker, xy: toScreen(marker.lat, marker.lng) }))
    .filter(({ marker, xy: [x, y] }) => {
      if (x < -20 || y < -20 || x > width + 20 || y > h + 20) return false;
      if (!marker.minor) return true;
      const cell = `${Math.round((x + originX) / MINOR_SPACING)}/${Math.round((y + originY) / MINOR_SPACING)}`;
      if (placed.has(cell)) return false;
      placed.add(cell);
      return true;
    })
    .sort((a, b) => rank(a.marker) - rank(b.marker));

  const local = (e: PointerEvent<HTMLDivElement>): XY => {
    const r = e.currentTarget.getBoundingClientRect();
    return [e.clientX - r.left, e.clientY - r.top];
  };
  /** Topmost marker near the pointer, otherwise the topmost line near it. */
  const hit = ([x, y]: XY, touch: boolean): { info: Info; marker?: MapMarker } | null => {
    const reach = touch ? 18 : 11;
    let best: (typeof dots)[number] | null = null;
    let bestDistance = reach;
    for (const d of dots) {
      // A pin can be clicked on its head as well as on its tip.
      const away = Math.min(Math.hypot(d.xy[0] - x, d.xy[1] - y), d.marker.pin ? Math.hypot(d.xy[0] - x, d.xy[1] - 25 - y) : Infinity);
      if ((d.marker.title || d.marker.onSelect) && away <= bestDistance) {
        best = d;
        bestDistance = away;
      }
    }
    if (best) return { marker: best.marker, info: { at: [best.marker.lat, best.marker.lng], title: best.marker.title, details: best.marker.details } };
    for (let i = lines.length - 1; i >= 0; i--) {
      const { path, xy } = lines[i];
      if (path.title && distanceToLine(x, y, xy) <= (touch ? 12 : 7)) return { info: { at: unproject(x + originX, y + originY, zoom), title: path.title, details: path.details } };
    }
    return null;
  };

  const onPointerDown = (e: PointerEvent<HTMLDivElement>) => {
    if ((e.target as HTMLElement).closest("button, a, [data-map-popup]")) return;
    e.currentTarget.setPointerCapture(e.pointerId);
    if (pointers.current.size === 0) travel.current = 0;
    pointers.current.set(e.pointerId, local(e));
    setHover(null);
  };
  const onPointerMove = (e: PointerEvent<HTMLDivElement>) => {
    const now = local(e);
    const before = pointers.current.get(e.pointerId);
    if (!before) {
      if (e.pointerType === "mouse") setHover((e.target as HTMLElement).closest("button, a, [data-map-popup]") ? null : (hit(now, false)?.info ?? null));
      return;
    }
    const [dx, dy] = [now[0] - before[0], now[1] - before[1]];
    travel.current += Math.hypot(dx, dy);
    const other = [...pointers.current].find(([id]) => id !== e.pointerId)?.[1];
    pointers.current.set(e.pointerId, now);
    if (other) {
      const was = Math.max(1, Math.hypot(before[0] - other[0], before[1] - other[1]));
      const is = Math.max(1, Math.hypot(now[0] - other[0], now[1] - other[1]));
      const mid: XY = [(now[0] + other[0]) / 2 - width / 2, (now[1] + other[1]) / 2 - h / 2];
      updateView((v) => zoomAround(pan(v, dx / 2, dy / 2), v.zoom + Math.log2(is / was), mid[0], mid[1]));
    } else if (travel.current > CLICK_SLOP) {
      setDragging(true);
      updateView((v) => pan(v, dx, dy));
    }
  };
  const release = (e: PointerEvent<HTMLDivElement>, cancelled: boolean) => {
    if (!pointers.current.delete(e.pointerId) || pointers.current.size > 0) return;
    setDragging(false);
    if (cancelled || travel.current > CLICK_SLOP) return;
    const found = hit(local(e), e.pointerType !== "mouse");
    setPinned(found?.info.title ? { key: dataKey, ...found.info } : null);
    found?.marker?.onSelect?.();
  };
  const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
    if (e.target !== e.currentTarget) return;
    const move: Record<string, XY> = { ArrowLeft: [80, 0], ArrowRight: [-80, 0], ArrowUp: [0, 80], ArrowDown: [0, -80] };
    if (move[e.key]) updateView((v) => pan(v, ...move[e.key]));
    else if (e.key === "+" || e.key === "=") updateView((v) => zoomAround(v, v.zoom + 1, 0, 0));
    else if (e.key === "-") updateView((v) => zoomAround(v, v.zoom - 1, 0, 0));
    else if (e.key === "0") setUserView(null);
    else if (e.key === "Escape") setPinned(null);
    else return;
    e.preventDefault();
  };
  const toggleFullscreen = () => {
    if (document.fullscreenElement) void document.exitFullscreen();
    else void ref.current?.requestFullscreen?.().catch(() => undefined);
  };

  const info = pinned ?? hover;
  const infoAt = info ? toScreen(info.at[0], info.at[1]) : null;
  const button = "grid size-9 place-items-center text-fg hover:bg-surface-2 focus-visible:bg-surface-2";

  return (
    <div
      ref={ref}
      tabIndex={0}
      className={cn("relative touch-none select-none overflow-hidden rounded-lg border border-border bg-surface-2", dragging ? "cursor-grabbing" : hover ? "cursor-pointer" : "cursor-grab", className)}
      style={{ height: fullscreen ? "100%" : height }}
      onPointerDown={onPointerDown}
      onPointerMove={onPointerMove}
      onPointerUp={(e) => release(e, false)}
      onPointerCancel={(e) => release(e, true)}
      onPointerLeave={() => setHover(null)}
      onDoubleClick={(e) => {
        if ((e.target as HTMLElement).closest("button, a, [data-map-popup]")) return;
        const r = e.currentTarget.getBoundingClientRect();
        const [px, py] = [e.clientX - r.left - width / 2, e.clientY - r.top - h / 2];
        updateView((v) => zoomAround(v, v.zoom + (e.shiftKey ? -1 : 1), px, py));
      }}
      onKeyDown={onKeyDown}
      role="application"
      aria-label={`${label}. Arrow keys move, plus and minus zoom, 0 shows everything.`}
    >
      {!rasterOnly && <BaseMap style={style} center={center} zoom={zoom} width={width} height={h} onUnavailable={() => setRasterOnly(true)} />}
      {tiles.map((t) => (
        // eslint-disable-next-line @next/next/no-img-element
        <img key={t.key} src={t.src} alt="" draggable={false} className="pointer-events-none absolute max-w-none" style={{ left: t.left, top: t.top, width: tileSize + 0.5, height: tileSize + 0.5 }} />
      ))}
      <svg className="pointer-events-none absolute inset-0" width={width} height={h} aria-hidden>
        {lines.map(({ path: p, xy }, i) => {
          const points = xy.map((q) => q.join(",")).join(" ");
          const strokeWidth = p.width ?? 3.5;
          return (
            <g key={i} opacity={p.opacity ?? 0.9} fill="none" strokeLinejoin="round" strokeLinecap="round">
              {!p.dashed && <polyline points={points} stroke={p.casing ?? "white"} strokeWidth={strokeWidth + 3} />}
              <polyline points={points} stroke={p.color ?? "#2563eb"} strokeWidth={strokeWidth} strokeDasharray={p.dashed ? "6 5" : undefined} />
            </g>
          );
        })}
        {lines
          .filter(({ path }) => path.arrows)
          .flatMap(({ path, xy }, i) =>
            arrowsAlong(xy, width, h).map((a, j) => (
              <path key={`${i}-${j}`} d="M-6,-7 L8,0 L-6,7 L-3,0 Z" transform={`translate(${a.x},${a.y}) rotate(${a.angle})`} fill="white" stroke={path.casing ?? path.color ?? "#2563eb"} strokeWidth={1.5} strokeLinejoin="round" />
            )),
          )}
        {dots.map(({ marker: m, xy: [x, y] }, i) => {
          if (m.pin)
            return (
              <g key={i} transform={`translate(${x},${y})`}>
                <ellipse cx={0} cy={1} rx={7} ry={3} fill="black" opacity={0.25} />
                <path d="M0,0 C-3,-9 -13,-14 -13,-25 A13,13 0 1 1 13,-25 C13,-14 3,-9 0,0 Z" fill={m.color ?? "#2563eb"} stroke="white" strokeWidth={2} />
                <circle cx={0} cy={-25} r={5} fill="white" />
                {m.label && (
                  <text x={18} y={-21} fontSize={13} fontWeight={700} fill="#111827" stroke="white" strokeWidth={4} strokeLinejoin="round" paintOrder="stroke">
                    {m.label}
                  </text>
                )}
              </g>
            );
          const r = m.emphasis ? 9 : m.minor ? 4 : 7;
          return (
            <g key={i}>
              {m.emphasis && <circle cx={x} cy={y} r={r + 6} fill={m.color ?? "#2563eb"} opacity={0.2} />}
              <circle cx={x} cy={y} r={r} fill={m.minor ? "white" : (m.color ?? "#2563eb")} stroke={m.minor ? (m.color ?? "#2563eb") : "white"} strokeWidth={m.minor ? 2 : 2.5} />
              {m.label && (
                <text x={x + r + 4} y={y + 4} fontSize={12} fontWeight={600} fill="#111827" stroke="white" strokeWidth={3} paintOrder="stroke">
                  {m.label}
                </text>
              )}
            </g>
          );
        })}
      </svg>
      {info && infoAt && infoAt[0] >= 0 && infoAt[1] >= 0 && infoAt[0] <= width && infoAt[1] <= h && (
        <div
          data-map-popup={pinned ? "" : undefined}
          role={pinned ? "status" : undefined}
          className={cn("absolute z-10 w-max max-w-60 rounded-md border border-border bg-surface px-3 py-2 text-[12px] shadow-card", pinned ? "cursor-auto select-text pr-8" : "pointer-events-none")}
          style={{
            left: Math.min(Math.max(infoAt[0], 125), Math.max(125, width - 125)),
            top: infoAt[1],
            transform: infoAt[1] > 130 ? "translate(-50%, calc(-100% - 14px))" : "translate(-50%, 14px)",
          }}
        >
          <div className="font-medium text-fg">{info.title}</div>
          {info.details?.map((d) => (
            <div key={d} className="text-fg-muted">
              {d}
            </div>
          ))}
          {pinned && (
            <button type="button" aria-label="Close" onClick={() => setPinned(null)} className="absolute right-1 top-1 grid size-6 place-items-center rounded text-fg-muted hover:bg-surface-2">
              <X className="size-3.5" />
            </button>
          )}
        </div>
      )}
      {drawn.length === 0 && (
        <div className="pointer-events-none absolute inset-0 grid place-items-center">
          <span className="rounded-md bg-surface/90 px-3 py-1.5 text-[13px] text-fg-muted shadow-card">{emptyLabel}</span>
        </div>
      )}
      <div className="absolute right-2 top-2 flex flex-col divide-y divide-border overflow-hidden rounded-md border border-border bg-surface shadow-card">
        <button type="button" aria-label="Zoom in" title="Zoom in" onClick={() => updateView((v) => zoomAround(v, v.zoom + 1, 0, 0))} className={button}>
          <Plus className="size-4" />
        </button>
        <button type="button" aria-label="Zoom out" title="Zoom out" onClick={() => updateView((v) => zoomAround(v, v.zoom - 1, 0, 0))} className={button}>
          <Minus className="size-4" />
        </button>
        <button type="button" aria-label="Show everything" title="Show everything" onClick={() => setUserView(null)} className={button}>
          <LocateFixed className="size-4" />
        </button>
        <button type="button" aria-label={fullscreen ? "Exit full screen" : "Full screen"} title={fullscreen ? "Exit full screen" : "Full screen"} onClick={toggleFullscreen} className={button}>
          {fullscreen ? <Shrink className="size-4" /> : <Expand className="size-4" />}
        </button>
      </div>
      {!rasterOnly && (
        <div role="group" aria-label="Map style" className="absolute left-2 top-2 flex overflow-hidden rounded-md border border-border bg-surface text-[12px] shadow-card">
          {STYLES.map((s) => (
            <button key={s.id} type="button" aria-pressed={style === s.id} onClick={() => setStyle(s.id)} className={cn("px-2.5 py-1.5", style === s.id ? "bg-accent font-medium text-white" : "text-fg-muted hover:bg-surface-2")}>
              {s.label}
            </button>
          ))}
        </div>
      )}
      <div className="absolute bottom-0 right-0 bg-surface/85 px-1.5 py-0.5 text-[10px] text-fg-muted">
        {!rasterOnly && (
          <>
            <a href="https://openfreemap.org" target="_blank" rel="noreferrer" className="underline">
              OpenFreeMap
            </a>{" "}
            ©{" "}
            <a href="https://www.openmaptiles.org/" target="_blank" rel="noreferrer" className="underline">
              OpenMapTiles
            </a>{" "}
          </>
        )}
        ©{" "}
        <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer" className="underline">
          OpenStreetMap
        </a>{" "}
        contributors
      </div>
    </div>
  );
}

const rank = (m: MapMarker) => (m.emphasis ? 2 : m.minor ? 0 : 1);
