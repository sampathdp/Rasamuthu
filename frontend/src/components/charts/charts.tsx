"use client";

/* Lightweight SVG charts (no chart library), themed with CSS variables.
 * Pattern adapted from the reference project's hand-written SVG charts:
 * responsive width via ResizeObserver, dashed gridlines, hover tooltip. */

import { useEffect, useRef, useState } from "react";
import { moneyShort } from "@/lib/format";

function useWidth<T extends HTMLElement>() {
  const ref = useRef<T>(null);
  const [w, setW] = useState(0);
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const ro = new ResizeObserver(() => setW(el.clientWidth));
    ro.observe(el);
    setW(el.clientWidth);
    return () => ro.disconnect();
  }, []);
  return [ref, w] as const;
}

export interface Series {
  name: string;
  color: string;
  data: number[];
}

/** Grouped column chart over shared category labels. */
export function ColumnChart({
  labels,
  series,
  height = 260,
  format = (n: number) => moneyShort(n, false),
  tooltipFormat = (n: number) => moneyShort(n),
  ariaLabel,
}: {
  labels: string[];
  series: Series[];
  height?: number;
  format?: (n: number) => string;
  tooltipFormat?: (n: number) => string;
  ariaLabel: string;
}) {
  const [ref, W] = useWidth<HTMLDivElement>();
  const [hi, setHi] = useState<number | null>(null);
  const pad = { l: 48, r: 8, t: 12, b: 26 };
  const H = height;
  const max = Math.max(1, ...series.flatMap((s) => s.data)) * 1.1;
  const nice = niceMax(max);
  const Y = (v: number) => pad.t + (1 - v / nice) * (H - pad.t - pad.b);
  const n = labels.length;
  const gw = W > 0 ? (W - pad.l - pad.r) / n : 0;
  const bw = Math.max(3, Math.min(22, (gw * 0.66) / series.length));
  const step = n > 16 ? Math.ceil(n / (W < 500 ? 6 : 10)) : W < 420 && n > 8 ? 2 : 1;

  return (
    <div ref={ref} className="relative w-full" style={{ height: H }} onMouseLeave={() => setHi(null)}>
      {W > 0 && (
        <svg
          width={W}
          height={H}
          role="img"
          aria-label={ariaLabel}
          className="block"
          onMouseMove={(e) => {
            const r = e.currentTarget.getBoundingClientRect();
            const i = Math.floor((e.clientX - r.left - pad.l) / gw);
            setHi(i >= 0 && i < n ? i : null);
          }}
        >
          {[0, 0.25, 0.5, 0.75, 1].map((f) => {
            const v = nice * f;
            return (
              <g key={f}>
                <line x1={pad.l} x2={W - pad.r} y1={Y(v)} y2={Y(v)} stroke="var(--border)" strokeDasharray={f === 0 ? undefined : "3 4"} />
                <text x={pad.l - 8} y={Y(v) + 4} textAnchor="end" fontSize="11" fill="var(--fg-subtle)" className="tnum">
                  {format(v)}
                </text>
              </g>
            );
          })}
          {hi !== null && <rect x={pad.l + gw * hi} y={pad.t} width={gw} height={H - pad.t - pad.b} fill="var(--surface-3)" opacity={0.6} />}
          {labels.map((l, i) =>
            i % step === 0 ? (
              <text key={i} x={pad.l + gw * i + gw / 2} y={H - 8} textAnchor="middle" fontSize="11" fill="var(--fg-subtle)">
                {l}
              </text>
            ) : null,
          )}
          {series.map((s, j) =>
            s.data.map((v, i) => {
              const x = pad.l + gw * i + gw / 2 - (series.length * bw) / 2 + j * bw;
              const y = Y(Math.max(0, v));
              return (
                <rect
                  key={`${j}-${i}`}
                  x={x + 1}
                  y={y}
                  width={Math.max(1, bw - 2)}
                  height={Math.max(0, H - pad.b - y)}
                  rx={2}
                  fill={s.color}
                  opacity={hi === null || hi === i ? 1 : 0.55}
                />
              );
            }),
          )}
        </svg>
      )}
      {hi !== null && W > 0 && (
        <div
          className="pointer-events-none absolute top-2 z-10 rounded-lg border border-border bg-surface px-3 py-2 text-[12px] shadow-pop"
          style={pad.l + gw * hi + gw / 2 > W / 2 ? { right: W - (pad.l + gw * hi) + 8 } : { left: pad.l + gw * (hi + 1) + 8 }}
        >
          <div className="mb-1 font-medium text-fg">{labels[hi]}</div>
          {series.map((s) => (
            <div key={s.name} className="flex items-center justify-between gap-4">
              <span className="flex items-center gap-1.5 text-fg-muted">
                <span className="size-2 rounded-sm" style={{ background: s.color }} />
                {s.name}
              </span>
              <span className="tnum font-medium text-fg">{tooltipFormat(s.data[hi])}</span>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}

function niceMax(v: number): number {
  const exp = Math.pow(10, Math.floor(Math.log10(v)));
  const f = v / exp;
  const nf = f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10;
  return nf * exp;
}

export function Legend({ items }: { items: { label: string; color: string }[] }) {
  return (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[12px] text-fg-muted">
      {items.map((i) => (
        <span key={i.label} className="flex items-center gap-1.5">
          <span className="size-2.5 rounded-sm" style={{ background: i.color }} aria-hidden />
          {i.label}
        </span>
      ))}
    </div>
  );
}

/** Donut with a side legend listing value and share. */
export function Donut({
  data,
  size = 148,
  thickness = 20,
  centerLabel,
  centerValue,
  format = (n: number) => moneyShort(n),
}: {
  data: { label: string; value: number; color: string }[];
  size?: number;
  thickness?: number;
  centerLabel?: string;
  centerValue?: string;
  format?: (n: number) => string;
}) {
  const total = data.reduce((a, d) => a + d.value, 0) || 1;
  const R = size / 2;
  const r = R - thickness / 2;
  const C = 2 * Math.PI * r;
  // Cumulative start offset of each slice, computed up front (no mutation during render).
  const starts = data.map((_, i) => data.slice(0, i).reduce((a, d) => a + d.value / total, 0));
  return (
    <div className="flex flex-col items-center gap-4 sm:flex-row sm:items-center">
      <div className="relative shrink-0" style={{ width: size, height: size }}>
        <svg width={size} height={size} className="-rotate-90" role="img" aria-label={`${centerLabel ?? "Breakdown"} chart`}>
          <circle cx={R} cy={R} r={r} fill="none" stroke="var(--surface-3)" strokeWidth={thickness} />
          {data.map((d, i) => {
            const frac = d.value / total;
            const len = Math.max(0, frac * C - 1.5);
            const off = starts[i] * C;
            return (
              <circle
                key={d.label}
                cx={R}
                cy={R}
                r={r}
                fill="none"
                stroke={d.color}
                strokeWidth={thickness}
                strokeDasharray={`${len} ${C - len}`}
                strokeDashoffset={-off}
              />
            );
          })}
        </svg>
        {(centerLabel || centerValue) && (
          <div className="absolute inset-0 flex flex-col items-center justify-center text-center">
            {centerValue && <span className="font-display text-[15px] font-semibold text-fg tnum">{centerValue}</span>}
            {centerLabel && <span className="text-[11px] text-fg-subtle">{centerLabel}</span>}
          </div>
        )}
      </div>
      <ul className="w-full min-w-0 space-y-1.5 text-[12.5px]">
        {data.map((d) => (
          <li key={d.label} className="flex items-center justify-between gap-3">
            <span className="flex min-w-0 items-center gap-2 text-fg-muted">
              <span className="size-2.5 shrink-0 rounded-sm" style={{ background: d.color }} aria-hidden />
              <span className="truncate">{d.label}</span>
            </span>
            <span className="shrink-0 tnum text-fg">
              {format(d.value)} <span className="text-fg-subtle">· {Math.round((d.value / total) * 100)}%</span>
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Horizontal progress bar used for stock and credit utilisation. */
export function Meter({ value, max, tone = "accent", label }: { value: number; max: number; tone?: "accent" | "success" | "warning" | "danger"; label?: string }) {
  const pct = max > 0 ? Math.min(100, (value / max) * 100) : 0;
  const color = { accent: "bg-accent", success: "bg-success", warning: "bg-warning", danger: "bg-danger" }[tone];
  return (
    <div
      className="h-1.5 w-full overflow-hidden rounded-full bg-surface-3"
      role="meter"
      aria-valuemin={0}
      aria-valuemax={max}
      aria-valuenow={value}
      aria-label={label}
    >
      <div className={`h-full rounded-full ${color}`} style={{ width: `${pct}%` }} />
    </div>
  );
}
