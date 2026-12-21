import type { LucideIcon } from "lucide-react";
import Link from "next/link";
import type { ReactNode } from "react";
import { cn } from "@/lib/cn";

export interface Crumb {
  label: string;
  href?: string;
}

export function Breadcrumbs({ items }: { items: Crumb[] }) {
  return (
    <nav aria-label="Breadcrumb" className="mb-1.5">
      <ol className="flex flex-wrap items-center gap-1.5 text-[11px] font-medium uppercase tracking-[0.1em] text-fg-subtle">
        {items.map((c, i) => (
          <li key={i} className="flex items-center gap-1">
            {i > 0 && <span aria-hidden className="text-border-strong">/</span>}
            {c.href ? (
              <Link href={c.href} className="hover:text-fg hover:underline">
                {c.label}
              </Link>
            ) : (
              <span aria-current={i === items.length - 1 ? "page" : undefined}>{c.label}</span>
            )}
          </li>
        ))}
      </ol>
    </nav>
  );
}

export function PageHeader({
  title,
  description,
  crumbs,
  actions,
  className,
}: {
  title: ReactNode;
  description?: ReactNode;
  crumbs?: Crumb[];
  actions?: ReactNode;
  className?: string;
}) {
  return (
    <div className={cn("no-print mb-6 flex flex-wrap items-end justify-between gap-x-4 gap-y-3", className)}>
      <div className="min-w-0">
        {crumbs && <Breadcrumbs items={crumbs} />}
        <h1 className="font-display text-2xl font-bold tracking-tight text-fg sm:text-[28px] sm:leading-9">{title}</h1>
        {description && <p className="mt-1 max-w-3xl text-[13px] text-fg-muted">{description}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

export function StatCard({
  label,
  value,
  icon: Icon,
  note,
  tone = "accent",
  children,
}: {
  label: string;
  value: ReactNode;
  icon?: LucideIcon;
  note?: ReactNode;
  tone?: "accent" | "success" | "warning" | "danger" | "info";
  children?: ReactNode;
}) {
  const iconTone = {
    accent: "bg-accent-soft text-accent",
    success: "bg-success-soft text-success",
    warning: "bg-warning-soft text-warning",
    danger: "bg-danger-soft text-danger",
    info: "bg-info-soft text-info",
  }[tone];
  return (
    <div className="flex min-w-0 flex-col rounded-xl border border-border bg-surface p-4 shadow-card">
      <div className="flex items-start justify-between gap-2">
        <span className="text-[13px] font-medium text-fg-muted">{label}</span>
        {Icon && (
          <span className={cn("grid size-8 shrink-0 place-items-center rounded-lg", iconTone)}>
            <Icon className="size-4" aria-hidden />
          </span>
        )}
      </div>
      <div className="mt-1 truncate font-display text-[22px] font-semibold tracking-tight text-fg tnum">{value}</div>
      {note && <div className="mt-1 text-[12px] text-fg-muted">{note}</div>}
      {children}
    </div>
  );
}

/** Two-column definition list for detail drawers and documents. */
export function DetailList({ items, className }: { items: [ReactNode, ReactNode][]; className?: string }) {
  return (
    <dl className={cn("divide-y divide-border text-[13px]", className)}>
      {items.map(([k, v], i) => (
        <div key={i} className="flex items-baseline justify-between gap-4 py-2">
          <dt className="shrink-0 text-fg-muted">{k}</dt>
          <dd className="min-w-0 text-right font-medium text-fg">{v}</dd>
        </div>
      ))}
    </dl>
  );
}

/** Search + filters bar above a table. */
export function Toolbar({ children, right }: { children: ReactNode; right?: ReactNode }) {
  return (
    <div className="flex flex-col gap-3 border-b border-border p-3 lg:flex-row lg:items-center lg:justify-between">
      <div className="flex flex-1 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">{children}</div>
      {right && <div className="flex items-center gap-2 text-[13px] text-fg-muted">{right}</div>}
    </div>
  );
}
