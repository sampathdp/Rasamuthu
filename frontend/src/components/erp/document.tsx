import type { ReactNode } from "react";
import { cn } from "@/lib/cn";
import { amount } from "@/lib/format";

/** Company and branch printed in the document header. */
export interface DocumentIssuer {
  name: string;
  lines: string[];
}

/** Print-friendly A4 document frame shared by GRNs and invoices. */
export function DocumentSheet({
  issuer,
  docTitle,
  docNumber,
  status,
  meta,
  parties,
  children,
  totals,
  notes,
  footerNote,
  signatures,
}: {
  issuer: DocumentIssuer;
  docTitle: string;
  docNumber: string;
  status: ReactNode;
  meta: [string, ReactNode][];
  parties: { title: string; lines: ReactNode[] }[];
  children: ReactNode;
  totals: ReactNode;
  notes?: string;
  footerNote: string;
  signatures: string[];
}) {
  return (
    <article className="print-area mx-auto max-w-[900px] rounded-xl border border-border bg-surface p-6 shadow-card sm:p-10 print:text-[12px]">
      <header className="flex flex-col gap-6 border-b-2 border-fg pb-5 sm:flex-row sm:items-start sm:justify-between">
        <div className="flex items-start gap-3">
          <div className="grid size-11 shrink-0 place-items-center rounded-lg bg-sidebar font-display text-lg font-bold text-white print:border print:border-black print:bg-white print:text-black">
            W
          </div>
          <div>
            <div className="font-display text-lg font-semibold leading-tight">{issuer.name}</div>
            <div className="mt-1 text-[12px] leading-relaxed text-fg-muted">
              {issuer.lines.map((line) => (
                <div key={line}>{line}</div>
              ))}
            </div>
          </div>
        </div>
        <div className="sm:text-right">
          <div className="font-display text-2xl font-semibold uppercase tracking-wide">{docTitle}</div>
          <div className="mt-1 font-mono text-[13px]">{docNumber}</div>
          <div className="mt-2">{status}</div>
        </div>
      </header>

      <div className="grid grid-cols-1 gap-6 border-b border-border py-5 sm:grid-cols-3">
        {parties.map((p) => (
          <div key={p.title}>
            <div className="eyebrow mb-1">{p.title}</div>
            <div className="space-y-0.5 text-[13px]">
              {p.lines.map((l, i) => (
                <div key={i} className={i === 0 ? "font-semibold" : "text-fg-muted"}>
                  {l}
                </div>
              ))}
            </div>
          </div>
        ))}
        <dl className="space-y-1 text-[13px]">
          {meta.map(([k, v]) => (
            <div key={k} className="flex justify-between gap-3">
              <dt className="text-fg-muted">{k}</dt>
              <dd className="text-right font-medium">{v}</dd>
            </div>
          ))}
        </dl>
      </div>

      <div className="py-5">{children}</div>

      <div className="flex flex-col gap-6 sm:flex-row sm:items-start sm:justify-between">
        <div className="max-w-sm text-[13px]">
          {notes && (
            <>
              <div className="eyebrow mb-1">Notes</div>
              <p className="whitespace-pre-line text-fg-muted">{notes}</p>
            </>
          )}
        </div>
        <div className="w-full sm:w-80">{totals}</div>
      </div>

      <div className="mt-14 grid grid-cols-2 gap-8 sm:grid-cols-3">
        {signatures.map((s) => (
          <div key={s} className="border-t border-fg-subtle pt-1.5 text-center text-[12px] text-fg-muted">
            {s}
          </div>
        ))}
      </div>

      <p className="mt-8 border-t border-border pt-3 text-center text-[11px] text-fg-subtle">{footerNote}</p>
    </article>
  );
}

export function TotalsTable({ rows, className }: { rows: { label: ReactNode; value: number; strong?: boolean; negative?: boolean }[]; className?: string }) {
  return (
    <dl className={cn("text-[13px]", className)}>
      {rows.map((r, i) => (
        <div
          key={i}
          className={cn(
            "flex items-baseline justify-between gap-4 py-1.5",
            r.strong && "mt-1 border-t-2 border-fg pt-2.5 text-[15px] font-semibold",
          )}
        >
          <dt className={r.strong ? "text-fg" : "text-fg-muted"}>{r.label}</dt>
          <dd className="tnum">
            {r.negative && r.value > 0 ? "− " : ""}
            {r.strong ? "LKR " : ""}
            {amount(r.value)}
          </dd>
        </div>
      ))}
    </dl>
  );
}
