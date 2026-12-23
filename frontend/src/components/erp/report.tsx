"use client";

/* Shared parts of report screens: period filter, Excel, CSV and PDF export, and a table that prints whole. */

import { Download, FileSpreadsheet, Printer } from "lucide-react";
import type { ReactNode } from "react";
import { reportTable } from "@/components/erp/report-kit";
import { Button } from "@/components/ui/button";
import { DateInput } from "@/components/ui/form";
import { downloadCsv } from "@/lib/csv";
import { date } from "@/lib/format";
import { downloadXlsx, type XlsxValue } from "@/lib/spreadsheet";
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
  /** Raw value for the CSV and Excel files. */
  csv: (row: T) => string | number;
  total?: ReactNode;
  align?: "right";
}

/** Right-aligned columns hold figures; a decimal point marks an amount. */
function xlsxValue(value: ReactNode, numeric: boolean): XlsxValue {
  if (typeof value === "number") return value;
  if (typeof value !== "string") return "";
  const plain = value.replace(/,/g, "");
  if (!numeric || plain.trim() === "" || !Number.isFinite(Number(plain))) return value;
  return plain.includes(".") ? { money: Number(plain) } : Number(plain);
}

/** "PDF" opens the browser print dialog, where the user picks "Save as PDF". */
export function ReportActions<T>({ filename, columns, rows }: { filename: string; columns: ReportColumn<T>[]; rows: T[] }) {
  const excel = () => {
    const body = rows.map((r) => columns.map((c) => xlsxValue(c.csv(r), c.align === "right")));
    if (columns.some((c) => c.total !== undefined)) body.push(columns.map((c) => xlsxValue(c.total, c.align === "right")));
    downloadXlsx(`${filename}.xlsx`, "Report", columns.map((c) => c.header), body);
  };

  return (
    <>
      <Button icon={FileSpreadsheet} disabled={!rows.length} onClick={excel}>
        Excel
      </Button>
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
export function ReportTable<T>({ title, period, subtitle, columns, rows, rowKey }: { title: string; period?: Period; subtitle?: string; columns: ReportColumn<T>[]; rows: T[]; rowKey: (row: T) => string }) {
  const issuer = useIssuer();
  const align = (c: ReportColumn<T>) => (c.align === "right" ? "text-right tnum" : "text-left");

  return (
    <div className="print-area print-report">
      <div className="hidden print:mb-3 print:block">
        <div className="text-base font-semibold">{issuer.name}</div>
        <div className="text-sm">
          {title}
          {period && `: ${date(period.from)} to ${date(period.to)}`}
          {subtitle && `: ${subtitle}`}
        </div>
      </div>
      <div className={reportTable.scroll}>
        <table className={reportTable.table}>
          <caption className="sr-only">{title}</caption>
          <thead>
            <tr>
              {columns.map((c) => (
                <th key={c.header} scope="col" className={`${reportTable.head} whitespace-nowrap ${align(c)}`}>
                  {c.header}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={rowKey(r)} className={reportTable.row}>
                {columns.map((c) => (
                  <td key={c.header} className={`${reportTable.cell} ${align(c)}`}>
                    {c.cell(r)}
                  </td>
                ))}
              </tr>
            ))}
            {rows.length === 0 && (
              <tr>
                <td colSpan={columns.length} className="px-3 py-12 text-center text-fg-muted">
                  Nothing to report for this period.
                </td>
              </tr>
            )}
          </tbody>
          {rows.length > 0 && (
            <tfoot>
              <tr>
                {columns.map((c) => (
                  <td key={c.header} className={`${reportTable.foot} ${align(c)}`}>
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
