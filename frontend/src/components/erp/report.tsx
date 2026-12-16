"use client";

/* Shared parts of report screens: period filter, CSV and PDF export, and a table that prints whole. */

import { Download, Printer } from "lucide-react";
import type { ReactNode } from "react";
import { Button } from "@/components/ui/button";
import { DateInput } from "@/components/ui/form";
import { downloadCsv } from "@/lib/csv";
import { date } from "@/lib/format";
import { useIssuer } from "@/lib/api/resources";

export interface Period {
  from: string;
  to: string;
}

export function PeriodFilter({ value, onChange }: { value: Period; onChange: (p: Period) => void }) {
  return (
    <div className="flex items-center gap-1.5">
      <DateInput aria-label="From date" value={value.from} max={value.to} onChange={(e) => onChange({ ...value, from: e.target.value })} className="sm:w-36" />
      <span className="text-fg-subtle">–</span>
      <DateInput aria-label="To date" value={value.to} min={value.from} onChange={(e) => onChange({ ...value, to: e.target.value })} className="sm:w-36" />
    </div>
  );
}

export interface ReportColumn<T> {
  header: string;
  /** Text shown on screen and in the PDF. */
  cell: (row: T) => ReactNode;
  /** Raw value for the CSV file. */
  csv: (row: T) => string | number;
  total?: ReactNode;
  align?: "right";
}

/** "PDF" opens the browser print dialog, where the user picks "Save as PDF". */
export function ReportActions<T>({ filename, columns, rows }: { filename: string; columns: ReportColumn<T>[]; rows: T[] }) {
  return (
    <>
      <Button icon={Download} disabled={!rows.length} onClick={() => downloadCsv(`${filename}.csv`, columns.map((c) => c.header), rows.map((r) => columns.map((c) => c.csv(r))))}>
        Export CSV
      </Button>
      <Button icon={Printer} disabled={!rows.length} onClick={() => window.print()}>
        PDF / Print
      </Button>
    </>
  );
}

/** Every row and column, no paging, so the printed report is complete. The heading only prints. */
export function ReportTable<T>({ title, period, columns, rows, rowKey }: { title: string; period: Period; columns: ReportColumn<T>[]; rows: T[]; rowKey: (row: T) => string }) {
  const issuer = useIssuer();
  const align = (c: ReportColumn<T>) => (c.align === "right" ? "text-right tnum" : "text-left");

  return (
    <div className="print-area print-report">
      <div className="hidden print:mb-3 print:block">
        <div className="text-base font-semibold">{issuer.name}</div>
        <div className="text-sm">
          {title}: {date(period.from)} to {date(period.to)}
        </div>
      </div>
      <div className="scrollbar-thin overflow-x-auto print:overflow-visible">
        <table className="w-full border-collapse text-[13px] print:text-[10px]">
          <caption className="sr-only">{title}</caption>
          <thead>
            <tr className="border-b border-border bg-surface-2/70">
              {columns.map((c) => (
                <th key={c.header} scope="col" className={`whitespace-nowrap px-3 py-2 text-[11px] font-semibold uppercase tracking-wider text-fg-subtle print:px-1 print:text-[9px] ${align(c)}`}>
                  {c.header}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={rowKey(r)} className="border-b border-border">
                {columns.map((c) => (
                  <td key={c.header} className={`px-3 py-2 print:px-1 print:py-1 ${align(c)}`}>
                    {c.cell(r)}
                  </td>
                ))}
              </tr>
            ))}
            {rows.length === 0 && (
              <tr>
                <td colSpan={columns.length} className="px-3 py-8 text-center text-fg-muted">
                  Nothing to report for this period.
                </td>
              </tr>
            )}
          </tbody>
          {rows.length > 0 && (
            <tfoot>
              <tr className="border-t-2 border-border font-semibold">
                {columns.map((c) => (
                  <td key={c.header} className={`px-3 py-2 print:px-1 ${align(c)}`}>
                    {c.total}
                  </td>
                ))}
              </tr>
            </tfoot>
          )}
        </table>
      </div>
    </div>
  );
}
