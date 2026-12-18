import type { ReactNode } from "react";
import { cn } from "@/lib/cn";
import { label } from "@/lib/format";

export type Tone = "neutral" | "accent" | "success" | "warning" | "danger" | "info";

const tones: Record<Tone, string> = {
  neutral: "bg-surface-3 text-fg-muted",
  accent: "bg-accent-soft text-accent",
  success: "bg-success-soft text-success",
  warning: "bg-warning-soft text-warning",
  danger: "bg-danger-soft text-danger",
  info: "bg-info-soft text-info",
};

const dots: Record<Tone, string> = {
  neutral: "bg-fg-subtle",
  accent: "bg-accent",
  success: "bg-success",
  warning: "bg-warning",
  danger: "bg-danger",
  info: "bg-info",
};

export function Badge({ tone = "neutral", dot, children, className }: { tone?: Tone; dot?: boolean; children: ReactNode; className?: string }) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[12px] font-medium leading-5 whitespace-nowrap",
        tones[tone],
        className,
      )}
    >
      {dot && <span className={cn("size-1.5 rounded-full", dots[tone])} aria-hidden />}
      {children}
    </span>
  );
}

/** Explicit status → tone mapping (no guessing from words). */
const STATUS_TONE: Record<string, Tone> = {
  Active: "success",
  Inactive: "neutral",
  Draft: "warning",
  Posted: "success",
  Pending: "warning",
  Confirmed: "success",
  Cash: "info",
  "In hand": "info",
  Deposited: "accent",
  Cleared: "success",
  Returned: "danger",
  Issued: "info",
  Credit: "accent",
  "In stock": "success",
  Low: "warning",
  "Out of stock": "danger",
  Overdue: "danger",
  Current: "success",
  Settled: "neutral",
  Unpaid: "warning",
  Opening: "neutral",
  GRN: "success",
  Sale: "accent",
  Adjustment: "warning",
  Cancelled: "neutral",
  Reversed: "danger",
  Partial: "warning",
  Paid: "success",
};

/** Accepts display labels ("Posted") and API values ("posted", "purchase_receipt"). */
export function StatusBadge({ status, className }: { status: string; className?: string }) {
  const text = label(status);
  return (
    <Badge tone={STATUS_TONE[text] ?? "neutral"} dot className={className}>
      {text}
    </Badge>
  );
}
