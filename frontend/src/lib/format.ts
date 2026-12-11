/* Formatting helpers — LKR currency and Sri Lankan date conventions (dd/mm/yyyy). */

const lkr = new Intl.NumberFormat("en-LK", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const qtyFmt = new Intl.NumberFormat("en-LK", { maximumFractionDigits: 3 });
const intFmt = new Intl.NumberFormat("en-LK", { maximumFractionDigits: 0 });

/** "LKR 12,450.00" */
export function money(n: number): string {
  return `LKR ${lkr.format(round2(n))}`;
}

/** "12,450.00" — for table cells where the column header states the currency. */
export function amount(n: number): string {
  return lkr.format(round2(n));
}

/** Compact amount for KPIs and chart axes: "LKR 1.25M", "LKR 845K". */
export function moneyShort(n: number, withCurrency = true): string {
  const a = Math.abs(n);
  let s: string;
  if (a >= 1e9) s = (n / 1e9).toFixed(2) + "B";
  else if (a >= 1e6) s = (n / 1e6).toFixed(2) + "M";
  else if (a >= 1e3) s = (n / 1e3).toFixed(1) + "K";
  else s = intFmt.format(n);
  return withCurrency ? `LKR ${s}` : s;
}

export function qty(n: number): string {
  return qtyFmt.format(n);
}

export function int(n: number): string {
  return intFmt.format(n);
}

export function pct(n: number, digits = 0): string {
  return `${n.toFixed(digits)}%`;
}

export function round2(n: number): number {
  return Math.round((n + Number.EPSILON) * 100) / 100;
}

const pad = (n: number) => String(n).padStart(2, "0");

/** ISO date or datetime -> "11/12/2026" */
export function date(iso: string | null | undefined): string {
  if (!iso) return "—";
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso);
  if (!m) return iso;
  return `${m[3]}/${m[2]}/${m[1]}`;
}

/** ISO datetime -> "11/12/2026, 14:05" (local time) */
export function dateTime(iso: string | null | undefined): string {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}, ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** "Thursday, 11 December 2026" */
export function longDate(d: Date): string {
  return d.toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
}

export function toISODate(d: Date): string {
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

export function todayISO(): string {
  return toISODate(new Date());
}

export function addDays(iso: string, days: number): string {
  const [y, m, d] = iso.split("-").map(Number);
  const dt = new Date(y, m - 1, d + days);
  return toISODate(dt);
}

/** Relative time for activity feeds: "5 min ago", "Yesterday", "3 days ago". */
export function relative(iso: string): string {
  const diff = Date.now() - new Date(iso).getTime();
  const min = Math.round(diff / 60000);
  if (min < 1) return "Just now";
  if (min < 60) return `${min} min ago`;
  const h = Math.round(min / 60);
  if (h < 24) return `${h} h ago`;
  const days = Math.round(h / 24);
  if (days === 1) return "Yesterday";
  if (days < 30) return `${days} days ago`;
  return date(iso);
}

const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
export function monthLabel(year: number, month0: number): string {
  return `${MONTHS[month0]} ${String(year).slice(2)}`;
}

/** Parses an API decimal string ("1485.00") for display and arithmetic hints. Empty or invalid gives 0. */
export function num(value: string | number | null | undefined): number {
  if (typeof value === "number") return Number.isFinite(value) ? value : 0;
  const n = Number.parseFloat(value ?? "");
  return Number.isFinite(n) ? n : 0;
}

/** "posted" → "Posted", "purchase_receipt" → "Purchase receipt". */
export function label(value: string | null | undefined): string {
  if (!value) return "";
  const text = value.replace(/_/g, " ");
  return text.charAt(0).toUpperCase() + text.slice(1);
}
