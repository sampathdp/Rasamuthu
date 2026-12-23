import type { GpsMatchedRoute, GpsPoint } from "@/lib/api/types";

export type LatLng = [number, number];
/** matched: along the road through the recorded points. link: estimated road. raw: straight line. */
export type LegKind = "matched" | "link" | "raw";

/** The way from one recorded point to the next. */
export interface RouteLeg {
  kind: LegKind;
  line: LatLng[];
  /** Playback position (0..1 of the whole day) where the leg starts and ends. */
  from: number;
  to: number;
}

const at = (p: GpsPoint): LatLng => [Number(p.latitude), Number(p.longitude)];

/** Approximate metres; exact enough for drawing and playback speed. */
function metres(a: LatLng, b: LatLng): number {
  const k = Math.cos((a[0] * Math.PI) / 180);
  return Math.hypot(b[0] - a[0], (b[1] - a[1]) * k) * 111_195;
}

const length = (line: LatLng[]) => line.reduce((sum, p, i) => (i === 0 ? 0 : sum + metres(line[i - 1], p)), 0);

/** Index of the vertex nearest to p, searching forward from `start` because the line is in travel order. */
function nearest(line: LatLng[], p: LatLng, start: number): number {
  let best = start;
  let bestDistance = Infinity;
  for (let i = start; i < line.length; i++) {
    const d = metres(line[i], p);
    if (d < bestDistance) {
      best = i;
      bestDistance = d;
    } else if (d > bestDistance + 500) break; // well past it: do not jump to a later pass of the same road
  }
  return best;
}

/** One leg per pair of consecutive points, using road geometry wherever the server has it. */
export function buildLegs(points: GpsPoint[], route: GpsMatchedRoute | undefined): RouteLeg[] {
  const links = new Map((route?.links ?? []).map((l) => [`${l.started_at}|${l.ended_at}`, l.line]));
  // A match split into several parts has holes, so its points keep straight legs; see splitParts.
  const matched = (route?.segments ?? []).filter((s) => s.status === "matched" && s.parts.length === 1);
  const legs: { kind: LegKind; line: LatLng[] }[] = [];
  let m = 0;
  let vertex = 0;
  for (let i = 1; i < points.length; i++) {
    const [a, b] = [points[i - 1], points[i]];
    // Points and segments are both in time order; the API sends UTC timestamps in one fixed format.
    while (m < matched.length && matched[m].ended_at < b.recorded_at) {
      m++;
      vertex = 0;
    }
    const link = links.get(`${a.recorded_at}|${b.recorded_at}`);
    if (m < matched.length && matched[m].started_at <= a.recorded_at) {
      const line = matched[m].parts[0];
      const end = b.recorded_at === matched[m].ended_at ? line.length - 1 : nearest(line, at(b), vertex);
      legs.push({ kind: "matched", line: line.slice(vertex, end + 1) });
      vertex = end;
    } else if (link && link.length > 1) {
      legs.push({ kind: "link", line: link });
    } else {
      legs.push({ kind: "raw", line: [at(a), at(b)] });
    }
  }
  const lengths = legs.map((l) => length(l.line));
  const total = lengths.reduce((s, x) => s + x, 0);
  // Every leg gets a little time, so playback also passes points recorded while standing still.
  const pause = Math.max(1, total / Math.max(200, legs.length * 4));
  const whole = total + pause * legs.length;
  let done = 0;
  return legs.map((leg, i) => {
    const from = done / whole;
    done += lengths[i] + pause;
    return { ...leg, from, to: i === legs.length - 1 ? 1 : done / whole };
  });
}

/** Road geometry of matches that were split into parts; drawn in addition to the straight legs. */
export const splitParts = (route: GpsMatchedRoute | undefined): LatLng[][] => (route?.segments ?? []).filter((s) => s.status === "matched" && s.parts.length > 1).flatMap((s) => s.parts);

/** Consecutive legs of one kind joined into single lines, so long days stay fast to draw. Estimated legs stay separate. */
export function joinLegs(legs: RouteLeg[]): { kind: LegKind; line: LatLng[]; first: number }[] {
  const out: { kind: LegKind; line: LatLng[]; first: number }[] = [];
  legs.forEach((leg, i) => {
    const last = out[out.length - 1];
    if (last && last.kind === leg.kind && leg.kind !== "link") last.line.push(...leg.line.slice(1));
    else out.push({ kind: leg.kind, line: [...leg.line], first: i });
  });
  return out;
}

/** Last recorded point reached at a playback position. */
export function pointIndexAt(legs: RouteLeg[], progress: number): number {
  let [lo, hi] = [0, legs.length];
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (legs[mid - 1].to <= progress + 1e-9) lo = mid;
    else hi = mid - 1;
  }
  return lo;
}

/** The part of a leg already travelled at a playback position; its last vertex is the current position. */
export function travelled(leg: RouteLeg, progress: number): LatLng[] {
  let left = Math.min(1, Math.max(0, (progress - leg.from) / (leg.to - leg.from))) * length(leg.line);
  const out: LatLng[] = [leg.line[0]];
  for (let i = 1; i < leg.line.length; i++) {
    const [a, b] = [leg.line[i - 1], leg.line[i]];
    const d = metres(a, b);
    if (d >= left) {
      const t = d === 0 ? 0 : left / d;
      out.push([a[0] + t * (b[0] - a[0]), a[1] + t * (b[1] - a[1])]);
      break;
    }
    out.push(b);
    left -= d;
  }
  return out;
}
