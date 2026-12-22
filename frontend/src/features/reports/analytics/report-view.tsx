"use client";

/*
 * One screen for every report of the catalogue. The applied filters, sort and page live in the
 * address, so they survive paging, the Back button and a shared link. All filtering, sorting and
 * totalling is done by the server.
 */

import { AlertCircle, ArrowDown, ArrowUp, ArrowUpDown, Banknote, BarChart3, Download, Hash, Percent, Printer, type LucideIcon } from "lucide-react";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { usePathSegments } from "@/lib/use-path";
import { useEffect, useState } from "react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Pagination } from "@/components/ui/data-table";
import { KpiCard, KpiGrid, reportTable } from "@/components/erp/report-kit";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { Notice } from "@/components/ui/states";
import { api, downloadFile, errorMessage } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { useIssuer } from "@/lib/api/resources";
import { cn } from "@/lib/cn";
import { useSession } from "@/lib/session";
import { FilterBar, type Values } from "./filter-bar";
import {
  GROUPS,
  formatValue,
  isNumeric,
  useCatalogue,
  useFilterOptions,
  type ReportCardDef,
  type ReportColumnDef,
  type ReportDefinition,
  type ReportResult,
  type ReportRow,
} from "./shared";

const KPI_ICON: Partial<Record<ReportCardDef["type"], LucideIcon>> = { money: Banknote, int: Hash, qty: Hash, percent: Percent, text: AlertCircle };
const KPI_TONES = ["accent", "info", "warning", "success", "danger"] as const;

/** The server's largest page, and so the longest report that can be printed. */
const PRINT_LIMIT = 5000;

/** The report named in the address. The static export pre-renders one placeholder page, so the key is read in the browser. */
export function ReportRoute() {
  const [, , key = ""] = usePathSegments();
  return <ReportView reportKey={key} />;
}

export function ReportView({ reportKey }: { reportKey: string }) {
  const catalogue = useCatalogue();
  const definition = catalogue.data?.reports.find((r) => r.key === reportKey);

  return (
    <QueryGate query={catalogue}>
      {definition ? (
        <ReportScreen key={definition.key} definition={definition} />
      ) : (
        <Notice tone="warning" title="Report not available">
          This report does not exist, or your role does not allow it.
        </Notice>
      )}
    </QueryGate>
  );
}

function ReportScreen({ definition }: { definition: ReportDefinition }) {
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const applied: Values = Object.fromEntries(params);
  const query = params.toString();

  const options = useFilterOptions();
  const result = useQuery<ReportResult>(`reports:run:${definition.key}:${query}`, () => api.get<ReportResult>(`reports/run/${definition.key}`, applied));

  const go = (values: Values) => {
    const next = new URLSearchParams(Object.entries(values).filter(([, v]) => v !== "")).toString();
    router.push(next ? `${pathname}?${next}` : pathname, { scroll: false });
  };
  /** A new filter, sort or page size starts again at the first page. */
  const change = (values: Values) => go({ ...applied, ...values, page: values.page ?? "" });

  const res = result.data;
  const issuer = useIssuer();
  const [printing, setPrinting] = useState<ReportResult | null>(null);
  useEffect(() => {
    if (printing) window.print();
  }, [printing]);
  // Ctrl+P without the button prints the page on screen.
  const printed = printing ?? res;
  const sort = applied.sort ?? "";

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Reports & Analytics", href: "/reports" }, { label: GROUPS[definition.group], href: `/reports/${definition.group}` }, { label: definition.title }]}
        title={definition.title}
        description={`${definition.description} Dates: ${definition.date_basis} Amounts in LKR.`}
        actions={<Actions definition={definition} applied={applied} disabled={!res} onPrint={setPrinting} />}
      />
      {/* Outside the header and the card, which are hidden on paper. */}
      {printed && <PrintCopy title={definition.title} company={issuer.name} result={printed} />}

      {res && res.data.summary.length > 0 && (
        <KpiGrid>
          {res.data.summary.map((c, i) => (
            <KpiCard key={c.label} label={c.label} value={formatValue(c.type, c.value)} note={c.note} icon={KPI_ICON[c.type] ?? BarChart3} tone={KPI_TONES[i % KPI_TONES.length]} />
          ))}
        </KpiGrid>
      )}

      <Card className="overflow-hidden print:hidden">
        <FilterBar key={query} definition={definition} options={options.data} applied={applied} onApply={(v) => go({ ...v, page: "" })} onReset={() => go({})} />
        <QueryGate query={result}>
          {res && (
            <>
              <div className="flex flex-wrap items-center gap-2 border-y border-border bg-surface-2/40 px-5 py-2.5 text-[12px] text-fg-muted">
                <span className="text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">Showing</span>
                {res.data.filters.length === 0 && <span>everything</span>}
                {res.data.filters.map((f) => (
                  <span key={f.name} className="rounded-full border border-border bg-surface-2 px-2 py-0.5">
                    {f.label}: <span className="text-fg">{f.value}</span>
                  </span>
                ))}
                {applied.search && <span className="rounded-full border border-border bg-surface-2 px-2 py-0.5">Search: {applied.search}</span>}
              </div>
              <ResultTable
                columns={res.data.columns}
                rows={res.data.rows}
                totals={res.data.totals}
                sort={sort}
                onSort={(key) => change({ sort: sort === key ? `-${key}` : sort === `-${key}` ? "" : key })}
              />
              {res.meta.total > 0 && (
                <Pagination
                  page={res.meta.current_page}
                  pages={res.meta.last_page}
                  total={res.meta.total}
                  pageSize={res.meta.per_page}
                  onPage={(p) => go({ ...applied, page: String(p) })}
                  onPageSize={(n) => change({ per_page: String(n) })}
                />
              )}
            </>
          )}
        </QueryGate>
      </Card>
    </>
  );
}

/** Export links and printing. The print copy is built from the whole filtered result. */
function Actions({
  definition,
  applied,
  disabled,
  onPrint,
}: {
  definition: ReportDefinition;
  applied: Values;
  disabled: boolean;
  onPrint: (result: ReportResult) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const print = async () => {
    setBusy(true);
    setProblem(null);
    try {
      const all = await api.get<ReportResult>(`reports/run/${definition.key}`, { ...applied, page: 1, per_page: PRINT_LIMIT });
      if (all.meta.total > PRINT_LIMIT) setProblem(`This report has ${all.meta.total} rows, too many to print. Narrow the filters or export it.`);
      else onPrint(all);
    } catch (error) {
      setProblem(errorMessage(error));
    } finally {
      setBusy(false);
    }
  };

  const exportAs = async (format: "csv" | "xlsx") => {
    setProblem(null);
    try {
      await downloadFile(`reports/export/${definition.key}`, { ...applied, format }, `${definition.key}.${format}`);
    } catch (error) {
      setProblem(errorMessage(error));
    }
  };

  const link = (format: "csv" | "xlsx", text: string) => (
    <button
      type="button"
      onClick={() => void exportAs(format)}
      className="inline-flex h-9 items-center gap-2 rounded-lg border border-border-strong bg-surface px-3.5 text-sm font-medium text-fg shadow-xs hover:bg-surface-2"
    >
      <Download className="size-4" aria-hidden />
      {text}
    </button>
  );

  return (
    <>
      {link("xlsx", "Excel")}
      {link("csv", "CSV")}
      <Button icon={Printer} loading={busy} disabled={disabled} onClick={() => void print()}>
        PDF / Print
      </Button>
      {problem && (
        <p role="alert" className="w-full text-right text-[12px] text-danger">
          {problem}
        </p>
      )}
    </>
  );
}

function PrintCopy({ title, company, result }: { title: string; company: string; result: ReportResult }) {
  return (
    <div className="print-area print-report hidden w-full print:block">
      <div className="mb-3">
        <div className="text-base font-semibold">{company}</div>
        <div className="text-sm font-semibold">{title}</div>
        <div className="text-[10px]">
          Generated {result.data.generated_at}
          {result.data.filters.map((f) => ` · ${f.label}: ${f.value}`)}
        </div>
        <div className="text-[10px]">{result.data.summary.map((c) => `${c.label}: ${formatValue(c.type, c.value)}`).join(" · ")}</div>
      </div>
      <ResultTable columns={result.data.columns} rows={result.data.rows} totals={result.data.totals} />
    </div>
  );
}

function ResultTable({
  columns,
  rows,
  totals,
  sort = "",
  onSort,
}: {
  columns: ReportColumnDef[];
  rows: ReportRow[];
  totals: Record<string, string | number>;
  sort?: string;
  /** Omit for a table that cannot be sorted, such as the printed copy. */
  onSort?: (key: string) => void;
}) {
  const align = (c: ReportColumnDef) => (isNumeric(c.type) ? "text-right tnum" : "text-left");
  const totalled = columns.some((c) => totals[c.key] !== undefined);

  return (
    <div className={reportTable.scroll}>
      <table className={reportTable.table}>
        <thead>
          <tr>
            {columns.map((c) => {
              const active = sort === c.key || sort === `-${c.key}`;
              const Arrow = !active ? ArrowUpDown : sort === c.key ? ArrowUp : ArrowDown;
              return (
                <th
                  key={c.key}
                  scope="col"
                  aria-sort={active ? (sort === c.key ? "ascending" : "descending") : undefined}
                  className={cn(reportTable.head, "whitespace-nowrap print:whitespace-normal", align(c))}
                >
                  {onSort && c.sortable ? (
                    <button type="button" onClick={() => onSort(c.key)} className={cn("inline-flex items-center gap-1 rounded uppercase tracking-wider hover:text-fg", active && "text-fg")}>
                      {c.label}
                      <Arrow className={cn("size-3", !active && "opacity-40")} aria-hidden />
                    </button>
                  ) : (
                    c.label
                  )}
                </th>
              );
            })}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, i) => (
            <tr key={i} className={reportTable.row}>
              {columns.map((c) => (
                <td key={c.key} className={cn(reportTable.cell, align(c))}>
                  <Cell column={c} row={row} />
                </td>
              ))}
            </tr>
          ))}
          {rows.length === 0 && (
            <tr>
              <td colSpan={columns.length} className="px-3 py-12 text-center text-fg-muted">
                Nothing to report for these filters.
              </td>
            </tr>
          )}
        </tbody>
        {totalled && rows.length > 0 && (
          <tfoot>
            <tr>
              {columns.map((c, i) => (
                <td key={c.key} className={cn(reportTable.foot, align(c))}>
                  {totals[c.key] !== undefined ? formatValue(c.type, totals[c.key]) : i === 0 ? "Total" : ""}
                </td>
              ))}
            </tr>
          </tfoot>
        )}
      </table>
    </div>
  );
}

const LINKS: Record<string, { path: string; permission: string }> = {
  invoice: { path: "/sales/invoices", permission: "sales.invoices.view" },
  receipt: { path: "/finance/receipts", permission: "collections.receipts.view" },
};

function Cell({ column, row }: { column: ReportColumnDef; row: ReportRow }) {
  const { can } = useSession();
  const text = formatValue(column.type, row[column.key], column.key);
  if (!column.link) return <>{text}</>;

  const [kind, idKey] = column.link.split(":");
  const target = LINKS[kind];
  return target && row[idKey] && can(target.permission) ? (
    <Link href={`${target.path}#view/${row[idKey]}`} className="text-accent hover:underline print:text-black print:no-underline">
      {text}
    </Link>
  ) : (
    <>{text}</>
  );
}
