"use client";

import { useState } from "react";
import { ReportToolbar } from "@/components/erp/report-kit";
import { PeriodFilter, ReportActions, ReportTable, type Period, type ReportColumn } from "@/components/erp/report";
import { Card } from "@/components/ui/card";
import { Select } from "@/components/ui/form";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { PageSkeleton } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { SalesSummaryRow } from "@/lib/api/types";
import { amount, date, int, num } from "@/lib/format";
import { useToday } from "@/lib/use-today";

const GROUPS = {
  day: "Day",
  customer: "Customer",
  sales_representative: "Sales representative",
  route: "Route",
  origin: "Origin",
} as const;

type GroupBy = keyof typeof GROUPS;

type MoneyKey = "cash_sales" | "credit_sales" | "returns_total" | "net_sales" | "tax" | "gross_sales" | "cost" | "gross_margin";

export function SalesSummaryView() {
  const today = useToday();
  const [picked, setPicked] = useState<Period | null>(null);
  const [groupBy, setGroupBy] = useState<GroupBy>("day");
  // Month to date until the user picks a period.
  const period = picked ?? (today ? { from: `${today.slice(0, 8)}01`, to: today } : null);
  const complete = !!period?.from && !!period.to && period.from <= period.to;

  const summary = useQuery<SalesSummaryRow[]>(complete ? `${PATHS.reports}:sales-summary:${period.from}:${period.to}:${groupBy}` : null, async () => {
    const res = await api.get<{ data: { rows: SalesSummaryRow[] } }>("reports/sales-summary", { date_from: period!.from, date_to: period!.to, group_by: groupBy });
    return res.data.rows;
  });

  if (!period) return <PageSkeleton />;
  const rows = summary.data ?? [];

  const label = (r: SalesSummaryRow) => (groupBy === "day" && r.group_label ? date(r.group_label) : (r.group_label ?? "Not assigned"));
  const money = (header: string, key: MoneyKey): ReportColumn<SalesSummaryRow> => ({
    header,
    align: "right",
    cell: (r) => amount(num(r[key])),
    csv: (r) => r[key] ?? "",
    total: amount(rows.reduce((a, r) => a + num(r[key]), 0)),
  });
  const columns: ReportColumn<SalesSummaryRow>[] = [
    { header: GROUPS[groupBy], cell: label, csv: label, total: "Total" },
    { header: "Invoices", align: "right", cell: (r) => int(r.invoice_count), csv: (r) => r.invoice_count, total: int(rows.reduce((a, r) => a + r.invoice_count, 0)) },
    money("Cash", "cash_sales"),
    money("Credit", "credit_sales"),
    money("Returns", "returns_total"),
    money("Net sales", "net_sales"),
    money("Tax", "tax"),
    money("Total incl. tax", "gross_sales"),
    money("Cost", "cost"),
    money("Margin", "gross_margin"),
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Reports" }, { label: "Sales Summary" }]}
        title="Sales Summary"
        description="Posted invoices less posted returns, in LKR. A return counts on its return date."
        actions={<ReportActions filename={`sales-summary-${period.from}-${period.to}`} columns={columns} rows={rows} />}
      />
      <Card className="overflow-hidden">
        <div className="no-print">
          <ReportToolbar right={<span className="tnum">{rows.length} rows</span>}>
            <PeriodFilter value={period} onChange={setPicked} />
            <Select aria-label="Group by" value={groupBy} onChange={(e) => setGroupBy(e.target.value as GroupBy)} className="sm:w-56">
              {Object.entries(GROUPS).map(([value, name]) => (
                <option key={value} value={value}>
                  By {name.toLowerCase()}
                </option>
              ))}
            </Select>
          </ReportToolbar>
        </div>
        {complete ? (
          <QueryGate query={summary}>
            <ReportTable title={`Sales summary by ${GROUPS[groupBy].toLowerCase()}`} period={period} columns={columns} rows={rows} rowKey={(r) => r.group_key ?? "none"} />
          </QueryGate>
        ) : (
          <p className="p-4 text-[13px] text-fg-muted">Choose a from date that is not after the to date.</p>
        )}
      </Card>
    </>
  );
}
