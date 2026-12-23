"use client";

import { Activity, Clock, Crosshair, History, MapPinned, Pause, Play, RefreshCw, Route as RouteIcon, SignalZero, TriangleAlert, Users } from "lucide-react";
import Link from "next/link";
import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from "react";
import { GpsMap, type MapMarker, type MapPath } from "@/components/erp/gps-map";
import { Badge, type Tone } from "@/components/ui/badge";
import { Button, ButtonLink } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, Field, Select } from "@/components/ui/form";
import { DetailList, PageHeader, StatCard } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { api, ApiError } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useReps } from "@/lib/api/resources";
import type { GpsHistory, GpsLatestRow, GpsPoint } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { dateTime, int } from "@/lib/format";
import { useToday } from "@/lib/use-today";
import { useAllRoutes } from "../routes/route-shared";
import { buildLegs, joinLegs, pointIndexAt, splitParts, travelled, type LatLng, type LegKind } from "./route-legs";

const STATUS: Record<GpsLatestRow["tracking_status"], { label: string; tone: Tone; color: string }> = {
  reporting: { label: "Reporting", tone: "success", color: "#16a34a" },
  stale: { label: "Stale", tone: "warning", color: "#d97706" },
  no_data: { label: "No data", tone: "neutral", color: "#6b7280" },
  day_off: { label: "Day off", tone: "info", color: "#0284c7" },
};

const timeOnly = (iso: string) => new Date(iso).toLocaleTimeString("en-LK", { hour: "2-digit", minute: "2-digit", timeZone: "Asia/Colombo" });
const ago = (minutes: number | null) => (minutes === null ? "—" : minutes < 60 ? `${minutes} min ago` : minutes < 1440 ? `${Math.floor(minutes / 60)} h ${minutes % 60} min ago` : `${Math.floor(minutes / 1440)} day(s) ago`);

const UPLOAD_NOTE =
  "Positions are recorded on the representative's phone (about every 60 seconds while tracking is on) and appear here after the phone synchronises. This is not continuous real-time tracking.";

/** GPS Monitoring Dashboard: latest uploaded position per representative. */
export function GpsMonitorView() {
  const routes = useAllRoutes();
  const [route, setRoute] = useState("");
  const [stale, setStale] = useState("15");
  const [statusFilter, setStatusFilter] = useState("");

  const query = { sales_route_id: route || undefined, stale_minutes: Number(stale) };
  const latest = useQuery<{ rows: GpsLatestRow[]; generatedAt: string }>(`${PATHS.gpsLatest}:${JSON.stringify(query)}`, async () => {
    const res = await api.get<{ data: GpsLatestRow[]; meta: { generated_at: string } }>(PATHS.gpsLatest, query);
    return { rows: res.data, generatedAt: res.meta.generated_at };
  });

  // Refresh every minute while the page is open.
  useEffect(() => {
    const t = setInterval(() => void latest.refetch(), 60_000);
    return () => clearInterval(t);
  }, [latest]);

  const all = useMemo(() => latest.data?.rows ?? [], [latest.data]);
  const rows = statusFilter ? all.filter((r) => r.tracking_status === statusFilter) : all;
  const count = (s: GpsLatestRow["tracking_status"]) => all.filter((r) => r.tracking_status === s).length;

  const markers: MapMarker[] = rows
    .filter((r) => r.latest_point)
    .map((r) => ({
      lat: Number(r.latest_point!.latitude),
      lng: Number(r.latest_point!.longitude),
      label: r.sales_representative.code ?? "",
      title: `${r.sales_representative.name} — ${dateTime(r.latest_point!.recorded_at)} (±${r.latest_point!.accuracy_meters ?? "?"} m)`,
      color: STATUS[r.tracking_status].color,
      emphasis: r.tracking_status === "reporting",
    }));

  const columns: Column<GpsLatestRow>[] = [
    {
      key: "rep",
      header: "Representative",
      sortValue: (r) => r.sales_representative.code ?? "",
      cell: (r) => (
        <div>
          <div className="font-medium text-fg">{r.sales_representative.name}</div>
          <div className="font-mono text-[11px] text-fg-muted">{r.sales_representative.code}</div>
        </div>
      ),
    },
    {
      key: "route",
      header: "Today's route",
      cell: (r) => (r.todays_route ? `${r.todays_route.code} · ${r.todays_route.name}` : <span className="text-fg-subtle">Not scheduled</span>),
      hideBelow: "md",
    },
    {
      key: "status",
      header: "Tracking",
      sortValue: (r) => r.tracking_status,
      cell: (r) => (
        <Badge tone={STATUS[r.tracking_status].tone} dot>
          {STATUS[r.tracking_status].label}
        </Badge>
      ),
    },
    {
      key: "last",
      header: "Last position",
      sortValue: (r) => r.latest_point?.recorded_at ?? "",
      cell: (r) =>
        r.latest_point ? (
          <div>
            <div className="text-fg">{dateTime(r.latest_point.recorded_at)}</div>
            <div className="text-[12px] text-fg-muted">{ago(r.minutes_since_last_point)}</div>
          </div>
        ) : (
          <span className="text-fg-subtle">Never reported</span>
        ),
    },
    { key: "received", header: "Received by server", cell: (r) => (r.last_received_at ? dateTime(r.last_received_at) : "—"), hideBelow: "xl" },
    { key: "accuracy", header: "Accuracy", align: "right", cell: (r) => (r.latest_point?.accuracy_meters ? `±${Math.round(Number(r.latest_point.accuracy_meters))} m` : "—"), hideBelow: "md" },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (r) => (
        <ButtonLink size="sm" variant="ghost" icon={History} href={`/gps/history#rep=${r.sales_representative.id}`}>
          History
        </ButtonLink>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="GPS Tracking"
        description="Latest uploaded position, last received time and tracking status of each sales representative."
        crumbs={[{ label: "Sales & Distribution" }, { label: "GPS Tracking" }]}
        actions={
          <>
            <Button icon={RefreshCw} loading={latest.loading} onClick={() => void latest.refetch()}>
              Refresh
            </Button>
            <ButtonLink href="/gps/history" variant="primary" icon={History}>
              Route history
            </ButtonLink>
          </>
        }
      />
      <Notice tone="info" icon={Clock} className="mb-4">
        {UPLOAD_NOTE}
      </Notice>
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Representatives" value={int(all.length)} icon={Users} />
        <StatCard label="Reporting" value={int(count("reporting"))} icon={Activity} tone="success" note={`Last point within ${stale} min`} />
        <StatCard label="Stale" value={int(count("stale"))} icon={TriangleAlert} tone="warning" />
        <StatCard label="No GPS data" value={int(count("no_data"))} icon={SignalZero} tone="info" />
      </div>
      <Card className="mb-4">
        <div className="grid gap-3 px-4 py-3 sm:grid-cols-2 lg:grid-cols-4">
          <Select aria-label="Route" value={route} onChange={(e) => setRoute(e.target.value)}>
            <option value="">All routes (today)</option>
            {(routes.data ?? []).map((r) => (
              <option key={r.id} value={r.id}>
                {r.code} · {r.name}
              </option>
            ))}
          </Select>
          <Select aria-label="Tracking status" value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)}>
            <option value="">Any status</option>
            <option value="reporting">Reporting</option>
            <option value="stale">Stale</option>
            <option value="no_data">No data</option>
            <option value="day_off">Day off</option>
          </Select>
          <Select aria-label="Stale after" value={stale} onChange={(e) => setStale(e.target.value)}>
            {["5", "15", "30", "60", "240"].map((m) => (
              <option key={m} value={m}>
                Stale after {m} min
              </option>
            ))}
          </Select>
        </div>
      </Card>
      <QueryGate query={latest}>
        <div className="grid gap-4 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
          <Card>
            <CardHeader title="Last known positions" description={latest.data ? `Updated ${dateTime(latest.data.generatedAt)}` : undefined} />
            <CardBody>
              <GpsMap markers={markers} height={460} emptyLabel="No representative has uploaded a GPS position yet." />
              <div className="mt-2 flex flex-wrap gap-3 text-[12px] text-fg-muted">
                {Object.values(STATUS).map((s) => (
                  <span key={s.label} className="flex items-center gap-1">
                    <span className="inline-block size-2.5 rounded-full" style={{ background: s.color }} /> {s.label}
                  </span>
                ))}
              </div>
            </CardBody>
          </Card>
          <Card>
            <DataTable
              rows={rows}
              columns={columns}
              rowKey={(r) => r.sales_representative.id}
              pageSize={15}
              dense
              empty={<EmptyState icon={Users} title="No representatives match the filters" description="The route filter uses today's visiting-day schedules." />}
            />
          </Card>
        </div>
      </QueryGate>
    </>
  );
}

/** "#rep=…&route=…&date=…" as present when the page loaded (links from other screens); null while pre-rendering. */
const noopSubscribe = () => () => {};
const readInitialHash = (() => {
  let first: string | null = null;
  return () => (first ??= window.location.hash.replace(/^#/, ""));
})();
function useInitialHashParams(): URLSearchParams | null {
  const raw = useSyncExternalStore(noopSubscribe, readInitialHash, () => null);
  return useMemo(() => (raw === null ? null : new URLSearchParams(raw)), [raw]);
}

const LEG_STYLE: Record<LegKind, Pick<MapPath, "color" | "casing" | "width" | "dashed">> = {
  matched: { color: "#2563eb", casing: "#1e3a8a", width: 5 },
  link: { color: "#60a5fa", casing: "#2563eb", width: 5 },
  raw: { color: "#6b7280", width: 2.5, dashed: true },
};
/** Seconds to play a whole day at normal speed. */
const PLAY_SECONDS = 30;

const metresAccuracy = (p: GpsPoint) => (p.accuracy_meters ? `±${Math.round(Number(p.accuracy_meters))} m` : "unknown");
const pointDetails = (p: GpsPoint) => [
  `Accuracy ${metresAccuracy(p)}`,
  ...(p.speed_mps ? [`Speed ${(Number(p.speed_mps) * 3.6).toFixed(0)} km/h`] : []),
  ...(p.event_type === "track" ? [] : [`Event: ${p.event_type}`]),
];

/** Representative GPS History: actual path for one day vs the planned route (customer list). */
export function GpsHistoryView() {
  const reps = useReps();
  const routes = useAllRoutes();
  const today = useToday();
  const initial = useInitialHashParams();
  // null = not changed by the user yet: fall back to the link parameters, then to today.
  const [repChoice, setRep] = useState<string | null>(null);
  const [routeChoice, setRoute] = useState<string | null>(null);
  const [dayChoice, setDay] = useState<string | null>(null);
  const rep = repChoice ?? initial?.get("rep") ?? "";
  const route = routeChoice ?? initial?.get("route") ?? "";
  const day = dayChoice ?? initial?.get("date") ?? today ?? "";
  const [gap, setGap] = useState("5");
  /** Playback position, 0..1 along the day's route; null shows the whole day. */
  const [progress, setProgress] = useState<number | null>(null);
  const [playing, setPlaying] = useState(false);
  const [speed, setSpeed] = useState(1);
  /** Tracking gap the map is zoomed to. */
  const [focusGap, setFocusGap] = useState<string | null>(null);
  const mapRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const h = new URLSearchParams();
    if (rep) h.set("rep", rep);
    else if (route) h.set("route", route);
    if (day) h.set("date", day);
    if (initial) window.history.replaceState(window.history.state, "", `${window.location.pathname}#${h.toString()}`);
  }, [rep, route, day, initial]);

  const ready = !!day && (!!rep || !!route);
  const query = { date: day, sales_representative_id: rep || undefined, sales_route_id: rep ? undefined : route || undefined, gap_minutes: Number(gap) };
  const history = useQuery<GpsHistory | null>(ready ? `${PATHS.gpsHistory}:${JSON.stringify(query)}` : null, async () => {
    try {
      return (await api.get<{ data: GpsHistory }>(PATHS.gpsHistory, query)).data;
    } catch (err) {
      if (err instanceof ApiError && err.code === "NO_SCHEDULE") return null;
      throw err;
    }
  });

  const h = history.data;
  const points = useMemo(() => h?.points ?? [], [h]);
  // Reset playback when another day or representative is loaded (adjusting state during render).
  const [shownHistory, setShownHistory] = useState(h);
  if (shownHistory !== h) {
    setShownHistory(h);
    setProgress(null);
    setPlaying(false);
    setFocusGap(null);
  }

  useEffect(() => {
    if (!playing) return;
    let last = performance.now();
    const t = setInterval(() => {
      const now = performance.now();
      const step = ((now - last) / 1000 / PLAY_SECONDS) * speed;
      last = now;
      setProgress((p) => Math.min(1, (p ?? 0) + step));
    }, 40);
    return () => clearInterval(t);
  }, [playing, speed]);
  if (playing && progress === 1) setPlaying(false);

  const legs = useMemo(() => buildLegs(points, h?.matched_route), [points, h]);
  const reached = progress === null ? points.length - 1 : pointIndexAt(legs, progress);
  const current: GpsPoint | undefined = progress === null ? undefined : points[reached];
  const next: GpsPoint | undefined = progress === null ? undefined : points[reached + 1];
  const partial = useMemo(() => (progress !== null && legs[reached] && progress > legs[reached].from + 1e-9 ? travelled(legs[reached], progress) : null), [legs, reached, progress]);
  const position: LatLng | null = partial ? partial[partial.length - 1] : points[reached] ? [Number(points[reached].latitude), Number(points[reached].longitude)] : null;
  const goTo = (index: number) => {
    setPlaying(false);
    setProgress(index <= 0 ? 0 : (legs[index - 1]?.to ?? 1));
  };
  const showGap = (from: string) => {
    setFocusGap(from);
    mapRef.current?.scrollIntoView({ behavior: "smooth", block: "nearest" });
  };

  const whole = useMemo<MapPath[]>(
    () => [
      ...joinLegs(legs).map((l) => {
        const [a, b] = [points[l.first], points[l.first + 1]];
        const text =
          l.kind === "link"
            ? { title: "Likely road (estimated)", details: [`${timeOnly(a.recorded_at)} – ${timeOnly(b.recorded_at)}`, "Nothing was recorded in between"] }
            : l.kind === "matched"
              ? { title: "Road-matched route", details: ["Follows the recorded points"] }
              : { title: "Straight line", details: ["No road found between these points"] };
        return { ...LEG_STYLE[l.kind], points: l.line, arrows: l.kind !== "raw", ...text };
      }),
      ...splitParts(h?.matched_route).map((part) => ({ ...LEG_STYLE.matched, points: part, arrows: true, title: "Road-matched route", details: ["Follows the recorded points"] })),
    ],
    [legs, points, h],
  );
  const fitTo = useMemo<LatLng[]>(() => {
    const i = focusGap === null ? -1 : points.findIndex((p) => p.recorded_at === focusGap);
    // Several points can share a timestamp; the gap starts at the last of them.
    const gapLeg = i < 0 ? undefined : legs.slice(i).find((_, k) => points[i + k + 1].recorded_at !== focusGap);
    return gapLeg ? gapLeg.line : [...whole.flatMap((p) => p.points), ...points.map((p) => [Number(p.latitude), Number(p.longitude)] as LatLng)];
  }, [focusGap, legs, points, whole]);
  // During playback the whole day stays visible but faint, and the part already travelled is drawn on top.
  const paths: MapPath[] =
    progress === null
      ? whole
      : [
          ...whole.map((p) => ({ ...p, opacity: 0.3, arrows: false })),
          ...joinLegs(legs.slice(0, reached)).map((l) => ({ ...LEG_STYLE[l.kind], points: l.line })),
          ...(partial ? [{ ...LEG_STYLE[legs[reached].kind], points: partial }] : []),
        ];
  const markers: MapMarker[] = points.map((p, i) => ({
    lat: Number(p.latitude),
    lng: Number(p.longitude),
    minor: p.event_type === "track",
    color: p.event_type === "track" ? "#1d4ed8" : "#7c3aed",
    title: `Point ${i + 1} · ${timeOnly(p.recorded_at)}`,
    details: pointDetails(p),
    onSelect: () => goTo(i),
  }));
  if (points.length > 0 && position) {
    const last = points[points.length - 1];
    markers.push({ lat: Number(points[0].latitude), lng: Number(points[0].longitude), label: progress === null ? "Start" : undefined, color: "#16a34a", pin: true, title: `Start · ${timeOnly(points[0].recorded_at)}`, details: pointDetails(points[0]) });
    markers.push(
      current
        ? { lat: position[0], lng: position[1], label: partial ? undefined : timeOnly(current.recorded_at), color: "#dc2626", emphasis: true }
        : { lat: position[0], lng: position[1], label: "Last", color: "#dc2626", emphasis: true, pin: true, title: `Last · ${timeOnly(last.recorded_at)}`, details: pointDetails(last) },
    );
  }

  const pointColumns: Column<GpsPoint & { i: number }>[] = [
    { key: "i", header: "#", cell: (p) => <span className="tnum text-fg-muted">{p.i + 1}</span>, width: "48px" },
    { key: "time", header: "Recorded", cell: (p) => dateTime(p.recorded_at) },
    { key: "pos", header: "Position", cell: (p) => <span className="font-mono text-[12px]">{`${Number(p.latitude).toFixed(5)}, ${Number(p.longitude).toFixed(5)}`}</span> },
    { key: "acc", header: "Accuracy", align: "right", cell: (p) => (p.accuracy_meters ? `±${Math.round(Number(p.accuracy_meters))} m` : "—") },
    { key: "speed", header: "Speed", align: "right", cell: (p) => (p.speed_mps ? `${(Number(p.speed_mps) * 3.6).toFixed(0)} km/h` : "—"), hideBelow: "md" },
    { key: "event", header: "Event", cell: (p) => (p.event_type === "track" ? <span className="text-fg-subtle">track</span> : <Badge tone="info">{p.event_type}</Badge>), hideBelow: "md" },
    {
      key: "go",
      header: <span className="sr-only">Show</span>,
      align: "right",
      cell: (p) => (
        <Button size="sm" variant="ghost" icon={Crosshair} onClick={() => { goTo(p.i); mapRef.current?.scrollIntoView({ behavior: "smooth", block: "nearest" }); }}>
          Show
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="Representative GPS History"
        description="Actual path recorded by the representative's phone, compared with the planned route for that day."
        crumbs={[{ label: "Sales & Distribution" }, { label: "GPS Tracking", href: "/gps" }, { label: "History" }]}
      />
      <Card className="mb-4">
        <div className="grid gap-3 px-4 py-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Representative">
            {(p) => (
              <Select {...p} value={rep} onChange={(e) => setRep(e.target.value)}>
                <option value="">— or choose a route —</option>
                {(reps.data ?? []).map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.code} · {r.name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
          <Field label="Route" hint={rep ? "Ignored when a representative is chosen" : "Uses the representative scheduled that day"}>
            {(p) => (
              <Select {...p} value={route} disabled={!!rep} onChange={(e) => setRoute(e.target.value)}>
                <option value="">Any</option>
                {(routes.data ?? []).map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.code} · {r.name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
          <Field label="Date">{(p) => <DateInput {...p} value={day} max={today ?? undefined} onChange={(e) => setDay(e.target.value)} />}</Field>
          <Field label="Report gaps longer than">
            {(p) => (
              <Select {...p} value={gap} onChange={(e) => setGap(e.target.value)}>
                {["3", "5", "10", "15", "30"].map((m) => (
                  <option key={m} value={m}>
                    {m} minutes
                  </option>
                ))}
              </Select>
            )}
          </Field>
        </div>
      </Card>

      {!ready ? (
        <Card>
          <EmptyState icon={MapPinned} title="Choose a representative (or route) and a date" description={UPLOAD_NOTE} />
        </Card>
      ) : (
        <QueryGate query={history}>
          {h === null ? (
            <Card>
              <EmptyState icon={RouteIcon} title="Nobody was scheduled on this route that day" description="Choose the representative directly to see their GPS history." />
            </Card>
          ) : h ? (
            <>
              <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatCard label="GPS points" value={int(h.summary.point_count)} icon={MapPinned} note={h.summary.truncated ? "Only the first 20,000 points are shown" : undefined} />
                <StatCard
                  label="First → last point"
                  value={h.summary.first_recorded_at ? `${timeOnly(h.summary.first_recorded_at)} – ${timeOnly(h.summary.last_recorded_at!)}` : "—"}
                  icon={Clock}
                  tone="info"
                />
                <StatCard label="Distance along points" value={`${h.summary.distance_km.toFixed(1)} km`} icon={Activity} tone="success" note="Straight lines between uploaded points" />
                <StatCard
                  label="Tracking gaps"
                  value={int(h.summary.gaps.length)}
                  icon={TriangleAlert}
                  tone={h.summary.gaps.length ? "warning" : "success"}
                  note={`> ${h.summary.gap_threshold_minutes} min without a point`}
                />
              </div>

              <div className="mb-4 grid gap-4 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
                <Card>
                  <CardHeader
                    title={`Actual route — ${h.sales_representative.name}`}
                    description="Path drawn from the GPS points uploaded by the device, in time order."
                    actions={
                      points.length > 1 && (
                        <>
                          <Button
                            size="sm"
                            icon={playing ? Pause : Play}
                            onClick={() => {
                              if (!playing && (progress === null || progress >= 1)) setProgress(0);
                              setPlaying(!playing);
                            }}
                          >
                            {playing ? "Pause" : progress === null || progress >= 1 ? "Play" : "Resume"}
                          </Button>
                          <Button size="sm" variant="ghost" aria-label={`Playback speed ${speed}x`} title="Playback speed" onClick={() => setSpeed(speed === 4 ? 1 : speed * 2)}>
                            {speed}×
                          </Button>
                          {(progress !== null || focusGap !== null) && (
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => {
                                setPlaying(false);
                                setProgress(null);
                                setFocusGap(null);
                              }}
                            >
                              Show all
                            </Button>
                          )}
                        </>
                      )
                    }
                  />
                  <CardBody>
                    <div ref={mapRef}>
                      <GpsMap paths={paths} markers={markers} fitTo={fitTo} fitKey={`${h.sales_representative.id}|${h.date}|${focusGap ?? ""}`} height={560} emptyLabel="No GPS data was uploaded for this representative on this date." />
                    </div>
                    {points.length > 0 && <p className="mt-2 text-[12px] text-fg-muted">Scroll or pinch to zoom, drag to move. Click a point or line for details, or a tracking gap to zoom to it.</p>}
                    {points.length > 0 && h.matched_route?.configured === false && (
                      <Notice tone="warning" icon={TriangleAlert} className="mt-2">
                        Road matching is not set up on the server, so points are joined with straight lines. These lines are not the road travelled.
                      </Notice>
                    )}
                    {points.length > 0 && h.matched_route?.configured !== false && (
                      <p className="mt-2 text-[12px] text-fg-muted">
                        <span className="font-medium text-[#2563eb]">Blue</span>: road-matched ({h?.matched_route?.matched_segments ?? 0} segments).{" "}
                        <span className="font-medium text-[#60a5fa]">Light blue</span>: likely road between two points, estimated because nothing was recorded in between.{" "}
                        <span className="font-medium">Grey dashed</span>: straight line, no road found
                        {h?.matched_route && h.matched_route.points_not_yet_processed > 0 ? ` (${h.matched_route.points_not_yet_processed} points not processed yet)` : ""}.
                      </p>
                    )}
                    {points.length > 1 && (
                      <div className="mt-3 flex items-center gap-3">
                        <input
                          type="range"
                          min={0}
                          max={1}
                          step={0.001}
                          value={progress ?? 1}
                          onChange={(e) => {
                            setPlaying(false);
                            setProgress(Number(e.target.value));
                          }}
                          className="w-full accent-[var(--color-accent)]"
                          aria-label="Playback position"
                        />
                        <span className="w-44 shrink-0 text-right text-[12px] tnum text-fg-muted">
                          {!current ? "All points" : partial && next ? `${timeOnly(current.recorded_at)} – ${timeOnly(next.recorded_at)}` : `${timeOnly(current.recorded_at)} · ${metresAccuracy(current)}`}
                        </span>
                      </div>
                    )}
                  </CardBody>
                </Card>

                <div className="space-y-4">
                  <Card>
                    <CardHeader title="Planned route" description="Scheduled route and customer visit order (customer list — no customer locations)." />
                    {h.planned.length === 0 ? (
                      <EmptyState icon={RouteIcon} title="No route planned" description="This representative had no visiting-day schedule on this weekday." />
                    ) : (
                      h.planned.map((p) => (
                        <div key={p.sales_route.id} className="border-b border-border last:border-0">
                          <div className="px-4 pt-3">
                            <Link href={`/distribution/routes#${p.sales_route.id}`} className="font-medium text-accent hover:underline">
                              {p.sales_route.code} · {p.sales_route.name}
                            </Link>
                            <div className="text-[12px] text-fg-muted">
                              {[p.sales_route.area, `${p.customers.length} customers`].filter(Boolean).join(" · ")}
                            </div>
                          </div>
                          <ol className="max-h-72 overflow-y-auto px-4 py-2 text-[13px] scrollbar-thin">
                            {p.customers.map((c) => (
                              <li key={c.id} className="flex gap-2 py-0.5">
                                <span className="w-6 text-right tnum text-fg-subtle">{c.visit_sequence}</span>
                                <span className="truncate text-fg">{c.name}</span>
                                <span className="ml-auto shrink-0 text-[12px] text-fg-muted">{c.city ?? ""}</span>
                              </li>
                            ))}
                            {p.customers.length === 0 && <li className="text-fg-subtle">No customers on the route that day.</li>}
                          </ol>
                        </div>
                      ))
                    )}
                  </Card>
                  <Card>
                    <CardHeader title="Tracking gaps" />
                    {h.summary.gaps.length === 0 ? (
                      <p className="px-4 py-3 text-[13px] text-fg-muted">{h.summary.point_count ? "No gaps above the threshold." : "No points uploaded."}</p>
                    ) : (
                      <ul className="max-h-56 divide-y divide-border overflow-y-auto text-[13px] scrollbar-thin">
                        {h.summary.gaps.map((g) => (
                          <li key={g.from}>
                            <button type="button" title="Show on the map" aria-pressed={focusGap === g.from} onClick={() => showGap(g.from)} className={cn("flex w-full justify-between px-4 py-1.5 text-left hover:bg-surface-2", focusGap === g.from && "bg-surface-2")}>
                            <span>
                              {timeOnly(g.from)} – {timeOnly(g.to)}
                            </span>
                            <span className={cn("tnum", g.minutes >= 30 ? "text-danger" : "text-warning")}>{g.minutes} min</span>
                            </button>
                          </li>
                        ))}
                      </ul>
                    )}
                    <CardBody className="border-t border-border">
                      <DetailList
                        items={[
                          ["Average accuracy", h.summary.average_accuracy_meters !== null ? `±${h.summary.average_accuracy_meters} m` : "—"],
                          ["Time zone", h.timezone],
                        ]}
                      />
                    </CardBody>
                  </Card>
                </div>
              </div>

              <Card>
                <CardHeader title="GPS points" description="Chronological list of uploaded points. Select one to show the path up to that moment." />
                <DataTable
                  rows={points.map((p, i) => ({ ...p, i }))}
                  columns={pointColumns}
                  rowKey={(p) => `${p.recorded_at}-${p.i}`}
                  pageSize={25}
                  dense
                  empty={<EmptyState icon={SignalZero} title="No GPS data for this date" description={UPLOAD_NOTE} />}
                />
              </Card>
            </>
          ) : null}
        </QueryGate>
      )}
    </>
  );
}
