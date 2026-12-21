/*
 * The look shared by every report: KPI tiles, the filter panel and the table styles.
 * Screens compose these so a report reads the same wherever it lives.
 */

import type { LucideIcon } from "lucide-react";
import type { FormEventHandler, ReactNode } from "react";
import { cn } from "@/lib/cn";

type Tone = "accent" | "success" | "warning" | "danger" | "info";

const TILE: Record<Tone, string> = {
  accent: "bg-accent-soft text-accent",
  success: "bg-success-soft text-success",
  warning: "bg-warning-soft text-warning",
  danger: "bg-danger-soft text-danger",
  info: "bg-info-soft text-info",
};

/** A row of KPI tiles. */
export function KpiGrid({ children, columns = 5 }: { children: ReactNode; columns?: 4 | 5 }) {
  return <div className={cn("no-print mb-4 grid grid-cols-2 gap-3 md:grid-cols-3", columns === 4 ? "xl:grid-cols-4" : "xl:grid-cols-5")}>{children}</div>;
}

/** Icon tile on top, the figure large beneath it, the label underneath. */
export function KpiCard({ label, value, icon: Icon, tone = "accent", note }: { label: string; value: ReactNode; icon?: LucideIcon; tone?: Tone; note?: ReactNode }) {
  return (
    <div className="flex min-w-0 flex-col gap-3 rounded-xl border border-border bg-surface p-4 shadow-card">
      {Icon && (
        <span className={cn("grid size-9 place-items-center rounded-lg", TILE[tone])}>
          <Icon className="size-[18px]" aria-hidden />
        </span>
      )}
      <div className="min-w-0">
        <div className="truncate font-display text-[22px] font-semibold leading-tight tracking-tight text-fg tnum">{value}</div>
        <div className="mt-1 text-[12px] text-fg-muted">{label}</div>
        {note && <div className="mt-0.5 truncate text-[11px] text-fg-subtle">{note}</div>}
      </div>
    </div>
  );
}

/** The card that holds the filters. Labels become small capitals, as on the reference. */
export function FilterPanel({ onSubmit, actions, children }: { onSubmit?: FormEventHandler<HTMLFormElement>; actions?: ReactNode; children: ReactNode }) {
  return (
    <form
      onSubmit={onSubmit}
      className={cn(
        "no-print space-y-5 p-4 sm:p-5",
        "[&_label]:text-[11px] [&_label]:font-semibold [&_label]:uppercase [&_label]:tracking-wider [&_label]:text-fg-subtle",
      )}
    >
      {children}
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </form>
  );
}

/** One titled group of filters. A rule separates it from the group above. */
export function FilterSection({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="[&+&]:border-t [&+&]:border-border [&+&]:pt-5">
      <h3 className="mb-3 text-[11px] font-semibold uppercase tracking-[0.12em] text-fg-subtle">{title}</h3>
      <div className="grid grid-cols-1 items-end gap-x-3 gap-y-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">{children}</div>
    </section>
  );
}

/** Table classes. Header and footer stay readable while a long report scrolls. */
export const reportTable = {
  scroll: "scrollbar-thin max-h-[70vh] overflow-auto print:max-h-none print:overflow-visible",
  table: "w-full border-separate border-spacing-0 text-[13px] print:border-collapse print:text-[9px]",
  head: "sticky top-0 z-10 border-b border-border bg-surface-2 px-4 py-3 text-[11px] font-semibold uppercase tracking-wider text-fg-subtle print:static print:px-1",
  row: "group transition-colors hover:bg-accent-soft/60",
  cell: "border-b border-border/70 px-4 py-2.5 align-middle text-fg group-last:border-b-0 print:px-1 print:py-1",
  foot: "sticky bottom-0 z-10 border-t-2 border-border bg-surface-2 px-4 py-3 font-semibold text-fg print:static print:px-1",
} as const;

/** The filter row of the screens that keep their filters in the page: controls left, a count right. */
export function ReportToolbar({ children, right }: { children: ReactNode; right?: ReactNode }) {
  return (
    <div className="no-print flex flex-col gap-3 border-b border-border p-4 sm:px-5 lg:flex-row lg:items-center lg:justify-between">
      <div className="flex flex-1 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">{children}</div>
      {right && <div className="flex items-center gap-2 rounded-full bg-surface-2 px-3 py-1 text-[12px] font-medium text-fg-muted">{right}</div>}
    </div>
  );
}
