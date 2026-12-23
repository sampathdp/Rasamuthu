"use client";

import { AlertTriangle, ClipboardList, Info, Percent, ShoppingCart, TrendingUp, Truck, Wallet } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { ColumnChart, Legend, Meter } from "@/components/charts/charts";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput, Select } from "@/components/ui/form";
import { ReportActions, ReportTable, type ReportColumn } from "@/components/erp/report";
import { KpiCard, KpiGrid, ReportToolbar, reportTable } from "@/components/erp/report-kit";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice, PageSkeleton } from "@/components/ui/states";
import { api, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useAging, useCustomers, useSuppliers } from "@/lib/api/resources";
import type { AgingRow, GoodsReceivedNote, SalesSummaryRow } from "@/lib/api/types";
import { amount, date, int, monthLabel, moneyShort, num, pct } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

/* ---------------- Purchase history ---------------- */

export function PurchaseHistoryView() {
  const suppliers = useSuppliers();
  const [q, setQ] = useState("");
  const [supplier, setSupplier] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = { status: "posted", supplier_id: supplier || undefined, date_from: from || undefined, date_to: to || undefined };
  const grns = useQuery<GoodsReceivedNote[]>(`${PATHS.grns}:history:${JSON.stringify(filters)}`, () => fetchAll<GoodsReceivedNote>(PATHS.grns, filters, 100, 20));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (grns.data ?? []).filter((g) => !t || [g.grn_number, g.supplier_delivery_reference ?? "", g.supplier?.name ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [grns.data, q]);

  const total = rows.reduce((a, g) => a + num(g.total_cost), 0);
  const bySupplier = useMemo(() => {
    const m = new Map<string, { name: string; total: number }>();
    for (const g of rows) {
      if (!g.supplier) continue;
      const r = m.get(g.supplier.id) ?? { name: g.supplier.name ?? "", total: 0 };
      r.total += num(g.total_cost);
      m.set(g.supplier.id, r);
    }
    return [...m.entries()].map(([id, r]) => ({ id, ...r })).sort((a, b) => b.total - a.total);
  }, [rows]);
  const top = bySupplier[0]?.total ?? 1;

  const columns: Column<GoodsReceivedNote>[] = [
    {
      key: "number",
      header: "GRN no.",
      sortValue: (g) => g.grn_number,
      cell: (g) => (
        <Link href={`/purchasing/grn#view/${g.id}`} className="font-mono text-[12px] text-accent hover:underline">
          {g.grn_number}
        </Link>
      ),
    },
    { key: "date", header: "Date", sortValue: (g) => g.received_date, cell: (g) => <span className="tnum">{date(g.received_date)}</span> },
    { key: "supplier", header: "Supplier", sortValue: (g) => g.supplier?.name ?? "", cell: (g) => <span className="font-medium">{g.supplier?.name}</span> },
    { key: "ref", header: "Supplier ref.", cell: (g) => <span className="font-mono text-[12px] text-fg-muted">{g.supplier_delivery_reference ?? "—"}</span>, hideBelow: "lg" },
    { key: "wh", header: "Warehouse", sortValue: (g) => g.warehouse?.name ?? "", cell: (g) => g.warehouse?.name, hideBelow: "md" },
    { key: "lines", header: "Lines", align: "right", sortValue: (g) => g.line_count ?? 0, cell: (g) => g.line_count ?? "—", hideBelow: "xl" },
    { key: "total", header: "Cost (LKR)", align: "right", sortValue: (g) => num(g.total_cost), cell: (g) => <span className="font-medium">{amount(num(g.total_cost))}</span> },
  ];

  // The whole filtered list, for the printed copy and the files.
  const exported: ReportColumn<GoodsReceivedNote>[] = [
    { header: "GRN", cell: (g) => g.grn_number, csv: (g) => g.grn_number, total: "Total" },
    { header: "Date", cell: (g) => date(g.received_date), csv: (g) => g.received_date },
    { header: "Supplier", cell: (g) => g.supplier?.name, csv: (g) => g.supplier?.name ?? "" },
    { header: "Supplier ref", cell: (g) => g.supplier_delivery_reference, csv: (g) => g.supplier_delivery_reference ?? "" },
    { header: "Warehouse", cell: (g) => g.warehouse?.name, csv: (g) => g.warehouse?.name ?? "" },
    { header: "Cost", align: "right", cell: (g) => amount(num(g.total_cost)), csv: (g) => g.total_cost ?? "", total: amount(total) },
  ];
  const range = [from && `from ${date(from)}`, to && `to ${date(to)}`].filter(Boolean).join(" ");

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Purchase History" }]}
        title="Purchase History"
        description="Posted goods received notes by supplier and period, at cost."
        actions={<ReportActions filename="purchase-history" columns={exported} rows={rows} />}
      />
      <div className="hidden print:block">
        <ReportTable title="Purchase history" subtitle={range || "all dates"} columns={exported} rows={rows} rowKey={(g) => g.id} />
      </div>
      <div className="print:hidden">
      <QueryGate query={grns}>
        <div className="mb-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
          <div className="grid grid-cols-2 gap-3 xl:col-span-1 xl:grid-cols-1">
            <KpiCard label="Purchases in view" value={moneyShort(total)} icon={ShoppingCart} tone="info" note={`${int(rows.length)} posted GRNs`} />
            <KpiCard label="Average GRN value" value={moneyShort(rows.length ? total / rows.length : 0)} icon={ClipboardList} note="At cost, excluding tax" />
          </div>
          <Card className="xl:col-span-2">
            <CardHeader title="Purchases by supplier" description="For the current filters" />
            <CardBody className="space-y-3">
              {bySupplier.length === 0 ? (
                <p className="text-[13px] text-fg-muted">No purchases in this period.</p>
              ) : (
                bySupplier.slice(0, 8).map((r) => (
                  <div key={r.id}>
                    <div className="mb-1 flex justify-between gap-3 text-[13px]">
                      <span className="truncate">{r.name}</span>
                      <span className="shrink-0 tnum text-fg-muted">
                        {moneyShort(r.total)} · {pct((r.total / Math.max(1, total)) * 100)}
                      </span>
                    </div>
                    <Meter value={r.total} max={top} label={`${r.name} purchases`} />
                  </div>
                ))
              )}
            </CardBody>
          </Card>
        </div>
      </QueryGate>
      <Card className="overflow-hidden">
        <ReportToolbar right={<span className="tnum">{rows.length} GRNs</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="GRN no., supplier, reference…" className="sm:w-64" label="Search purchase history" />
          <Select aria-label="Filter by supplier" value={supplier} onChange={(e) => setSupplier(e.target.value)} className="sm:w-52">
            <option value="">All suppliers</option>
            {(suppliers.data ?? []).map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
          {(q || supplier || from || to) && (
            <Button
              size="sm"
              variant="ghost"
              onClick={() => {
                setQ("");
                setSupplier("");
                setFrom("");
                setTo("");
              }}
            >
              Clear filters
            </Button>
          )}
        </ReportToolbar>
        <DataTable
            report
          rows={rows}
          columns={columns}
          rowKey={(g) => g.id}
          initialSort={{ key: "date", dir: "desc" }}
          caption="Purchase history"
          empty={<EmptyState icon={Truck} title="No posted GRNs match" description="Adjust or clear the filters." />}
        />
      </Card>
      </div>
    </>
  );
}

/* ---------------- Customer outstanding ---------------- */

interface OutstandingRow {
  customerId: string;
  code: string;
  name: string;
  creditLimit: number;
  creditDays: number | null;
  notDue: number;
  d1_30: number;
  d31_60: number;
  d61_90: number;
  d90p: number;
  opening: number;
  /** Receipts not yet applied to an invoice: already paid, so deducted from the total. */
  unallocated: number;
  total: number;
}

const toRow = (r: AgingRow, creditDays: number | null, unallocated: number): OutstandingRow => ({
  customerId: r.customer_id,
  code: r.code,
  name: r.name,
  creditLimit: num(r.credit_limit),
  creditDays,
  notDue: num(r.not_due),
  d1_30: num(r.days_1_30),
  d31_60: num(r.days_31_60),
  d61_90: num(r.days_61_90),
  d90p: num(r.days_over_90),
  opening: num(r.opening_balance),
  unallocated,
  total: Math.round((num(r.total_due) - unallocated) * 100) / 100,
});

type Bucket = "opening" | "notDue" | "d1_30" | "d31_60" | "d61_90" | "d90p" | "unallocated" | "total";

export function OutstandingView() {
  const today = useToday();
  const [asOf, setAsOf] = useState("");
  const date_ = asOf || today || "";
  const aging = useAging(date_, !!date_);
  const customers = useCustomers();
  const [q, setQ] = useState("");
  const [only, setOnly] = useState("");

  const report = useMemo(() => {
    const days = new Map((customers.data ?? []).map((c) => [c.id, c.credit.credit_days]));
    const advances = aging.data?.unallocated_receipts_by_customer_id ?? {};
    return (aging.data?.rows ?? []).map((r) => toRow(r, days.get(r.customer_id) ?? null, num(advances[r.customer_id]))).filter((r) => r.total !== 0 || r.unallocated !== 0);
  }, [aging.data, customers.data]);

  const overdueOf = (r: OutstandingRow) => r.d1_30 + r.d31_60 + r.d61_90 + r.d90p;
  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return report.filter(
      (r) =>
        (!t || r.name.toLowerCase().includes(t) || r.code.toLowerCase().includes(t)) &&
        (!only || (only === "overdue" ? overdueOf(r) > 0 : r.creditLimit > 0 && r.total > r.creditLimit)),
    );
  }, [report, q, only]);

  if (!date_) return <PageSkeleton />;
  const sum = (k: Bucket, list: OutstandingRow[] = report) => list.reduce((a, r) => a + r[k], 0);
  const total = sum("total");
  const overdue = sum("d1_30") + sum("d31_60") + sum("d61_90") + sum("d90p");
  const over = report.filter((r) => r.creditLimit > 0 && r.total > r.creditLimit);

  const columns: Column<OutstandingRow>[] = [
    {
      key: "customer",
      header: "Customer",
      sortValue: (r) => r.name,
      cell: (r) => (
        <div className="min-w-[170px]">
          <div className="font-medium">{r.name}</div>
          <div className="text-[12px] text-fg-muted">
            {r.code}
            {r.creditDays != null ? ` · ${r.creditDays} days` : ""}
          </div>
        </div>
      ),
    },
    { key: "opening", header: "Opening balance", align: "right", sortValue: (r) => r.opening, cell: (r) => amt(r.opening), hideBelow: "md" },
    { key: "notDue", header: "Not yet due", align: "right", sortValue: (r) => r.notDue, cell: (r) => amt(r.notDue), hideBelow: "md" },
    { key: "d1", header: "1–30", align: "right", sortValue: (r) => r.d1_30, cell: (r) => amt(r.d1_30, "warning"), hideBelow: "lg" },
    { key: "d31", header: "31–60", align: "right", sortValue: (r) => r.d31_60, cell: (r) => amt(r.d31_60, "danger"), hideBelow: "lg" },
    { key: "d61", header: "61–90", align: "right", sortValue: (r) => r.d61_90, cell: (r) => amt(r.d61_90, "danger"), hideBelow: "xl" },
    { key: "d90", header: "90+", align: "right", sortValue: (r) => r.d90p, cell: (r) => amt(r.d90p, "danger"), hideBelow: "lg" },
    { key: "unallocated", header: "Unallocated receipts", align: "right", sortValue: (r) => r.unallocated, cell: (r) => amt(r.unallocated), hideBelow: "lg" },
    { key: "total", header: "Outstanding", align: "right", sortValue: (r) => r.total, cell: (r) => <span className="font-semibold">{amount(r.total)}</span> },
    {
      key: "limit",
      header: "Credit used",
      align: "right",
      sortValue: (r) => (r.creditLimit ? r.total / r.creditLimit : 0),
      cell: (r) => {
        if (!r.creditLimit) return <span className="text-fg-subtle">No limit</span>;
        const ratio = r.total / r.creditLimit;
        return (
          <div className="ml-auto w-32">
            <div className={`text-[12px] tnum ${ratio > 1 ? "font-medium text-danger" : ""}`}>
              {pct(ratio * 100)} of {moneyShort(r.creditLimit, false)}
            </div>
            <div className="mt-1">
              <Meter value={r.total} max={r.creditLimit} tone={ratio > 1 ? "danger" : ratio > 0.8 ? "warning" : "accent"} label="Credit used" />
            </div>
          </div>
        );
      },
      hideBelow: "sm",
    },
  ];

  const buckets: [Bucket, string, string][] = [
    ["opening", "Opening balance", "var(--chart-2)"],
    ["notDue", "Not yet due", "var(--chart-3)"],
    ["d1_30", "1–30 days", "var(--chart-4)"],
    ["d31_60", "31–60 days", "var(--chart-6)"],
    ["d61_90", "61–90 days", "var(--chart-5)"],
    ["d90p", "Over 90 days", "var(--danger)"],
  ];

  const figure = (header: string, key: Bucket): ReportColumn<OutstandingRow> => ({
    header,
    align: "right",
    cell: (r) => amount(r[key]),
    csv: (r) => r[key].toFixed(2),
    total: amount(sum(key, rows)),
  });
  const exported: ReportColumn<OutstandingRow>[] = [
    { header: "Code", cell: (r) => r.code, csv: (r) => r.code, total: "Total" },
    { header: "Customer", cell: (r) => r.name, csv: (r) => r.name },
    figure("Opening balance", "opening"),
    figure("Not yet due", "notDue"),
    figure("1-30", "d1_30"),
    figure("31-60", "d31_60"),
    figure("61-90", "d61_90"),
    figure("90+", "d90p"),
    figure("Unallocated receipts", "unallocated"),
    figure("Outstanding", "total"),
    { header: "Credit limit", align: "right", cell: (r) => amount(r.creditLimit), csv: (r) => r.creditLimit.toFixed(2) },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Customer Outstanding" }]}
        title="Customer Outstanding Summary"
        description="Opening balances brought forward plus open posted invoices, aged by days past the due date."
        actions={
          <>
            <DateInput aria-label="As of date" value={date_} max={today ?? undefined} onChange={(e) => setAsOf(e.target.value)} className="w-40" />
            <ReportActions filename={`customer-outstanding-${date_}`} columns={exported} rows={rows} />
          </>
        }
      />
      <div className="hidden print:block">
        <ReportTable title="Customer outstanding" subtitle={`as of ${date(date_)}`} columns={exported} rows={rows} rowKey={(r) => r.customerId} />
      </div>
      <div className="print:hidden">
      <QueryGate query={aging}>
        <KpiGrid columns={4}>
          <KpiCard label="Total outstanding" value={moneyShort(total)} icon={Wallet} note={`${report.length} customers with a balance`} />
          <KpiCard label="Not yet due" value={moneyShort(sum("notDue"))} icon={TrendingUp} tone="success" note={pct((sum("notDue") / Math.max(1, total)) * 100) + " of balance"} />
          <KpiCard label="Overdue" value={moneyShort(overdue)} icon={AlertTriangle} tone="warning" note={pct((overdue / Math.max(1, total)) * 100) + " of balance"} />
          <KpiCard
            label="Over credit limit"
            value={int(over.length)}
            icon={AlertTriangle}
            tone={over.length ? "danger" : "success"}
            note={over.map((r) => r.name).slice(0, 2).join(", ") || "None"}
          />
        </KpiGrid>
        <Card className="mb-4">
          <CardHeader title="Ageing profile" description="Share of outstanding balance by days past due" />
          <CardBody>
            <div className="flex h-3 overflow-hidden rounded-full bg-surface-3" role="img" aria-label="Ageing profile bar">
              {buckets.map(([k, , c]) => (
                <div key={k} style={{ width: `${(Math.max(0, sum(k)) / Math.max(1, total)) * 100}%`, background: c }} />
              ))}
            </div>
            <div className="mt-3">
              <Legend items={buckets.map(([k, l, c]) => ({ label: `${l} ${moneyShort(sum(k))}`, color: c }))} />
            </div>
          </CardBody>
        </Card>
        <Card>
          <ReportToolbar right={<span className="tnum">{rows.length} customers</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search customer…" className="sm:w-64" label="Search outstanding" />
            <Select aria-label="Show" value={only} onChange={(e) => setOnly(e.target.value)} className="sm:w-48">
              <option value="">All with a balance</option>
              <option value="overdue">Overdue only</option>
              <option value="over">Over credit limit</option>
            </Select>
          </ReportToolbar>
          <DataTable
            report
            rows={rows}
            columns={columns}
            rowKey={(r) => r.customerId}
            initialSort={{ key: "total", dir: "desc" }}
            caption="Customer outstanding"
            empty={<EmptyState icon={Wallet} title="No outstanding balances match" />}
            footer={
              <tr>
                <td className={reportTable.foot}>Total ({rows.length})</td>
                <td className={`${reportTable.foot} hidden text-right tnum md:table-cell`}>{amount(sum("opening", rows))}</td>
                <td className={`${reportTable.foot} hidden text-right tnum md:table-cell`}>{amount(sum("notDue", rows))}</td>
                <td className={`${reportTable.foot} hidden text-right tnum lg:table-cell`}>{amount(sum("d1_30", rows))}</td>
                <td className={`${reportTable.foot} hidden text-right tnum lg:table-cell`}>{amount(sum("d31_60", rows))}</td>
                <td className={`${reportTable.foot} hidden text-right tnum xl:table-cell`}>{amount(sum("d61_90", rows))}</td>
                <td className={`${reportTable.foot} hidden text-right tnum lg:table-cell`}>{amount(sum("d90p", rows))}</td>
                <td className={`${reportTable.foot} hidden text-right tnum lg:table-cell`}>{amount(sum("unallocated", rows))}</td>
                <td className={`${reportTable.foot} text-right tnum`}>{amount(sum("total", rows))}</td>
                <td className={`${reportTable.foot} hidden sm:table-cell`} />
              </tr>
            }
          />
        </Card>
      </QueryGate>
      <Notice tone="info" icon={Info} className="mt-3">
        Balances come from the opening balance brought forward plus posted invoices less allocated receipts and credit notes. Opening balances are not aged. Receipts not yet applied to an invoice are deducted from the outstanding total. Open a customer
        from{" "}
        <Link href="/customers" className="font-medium text-accent hover:underline">
          Customers
        </Link>{" "}
        to see their invoices.
      </Notice>
      </div>
    </>
  );
}

function amt(n: number, tone?: "warning" | "danger") {
  if (n <= 0) return <span className="text-fg-subtle">—</span>;
  return <span className={tone === "danger" ? "text-danger" : tone === "warning" ? "text-warning" : ""}>{amount(n)}</span>;
}

/* ---------------- Basic financial overview ---------------- */

interface MonthRow {
  key: string;
  label: string;
  invoices: number;
  gross: number;
  net: number;
  tax: number;
  cost: number;
  margin: number;
  cash: number;
  credit: number;
  purchases: number;
}

/** The first day of the month `back` months before the month of `iso`. */
function monthStart(iso: string, back: number): string {
  const y = Number(iso.slice(0, 4));
  const m = Number(iso.slice(5, 7)) - 1 - back;
  const d = new Date(Date.UTC(y, m, 1));
  return d.toISOString().slice(0, 10);
}

export function FinancialOverviewView() {
  const { can } = useSession();
  // The server leaves cost out for everyone else, so nothing built on it is shown.
  const seesCost = can("inventory.costs.view");
  const today = useToday();
  const from = today ? monthStart(today, 11) : null;

  const data = useQuery(from && today ? `${PATHS.reports}:overview:${from}:${today}` : null, async () => {
    const [summary, grns] = await Promise.all([
      api.get<{ data: { rows: SalesSummaryRow[] } }>("reports/sales-summary", { date_from: from, date_to: today, group_by: "day" }),
      fetchAll<GoodsReceivedNote>(PATHS.grns, { status: "posted", date_from: from, date_to: today }, 100, 50).catch(() => null),
    ]);
    return { days: summary.data.rows, grns };
  });

  const rows = useMemo<MonthRow[]>(() => {
    if (!from) return [];
    const months: MonthRow[] = [];
    for (let i = 11; i >= 0; i--) {
      const start = monthStart(today!, i);
      const y = Number(start.slice(0, 4));
      const m = Number(start.slice(5, 7)) - 1;
      months.push({ key: start.slice(0, 7), label: monthLabel(y, m), invoices: 0, gross: 0, net: 0, tax: 0, cost: 0, margin: 0, cash: 0, credit: 0, purchases: 0 });
    }
    const byKey = new Map(months.map((m) => [m.key, m]));
    for (const d of data.data?.days ?? []) {
      const r = byKey.get((d.group_key ?? "").slice(0, 7));
      if (!r) continue;
      r.invoices += d.invoice_count;
      r.gross += num(d.gross_sales);
      r.net += num(d.net_sales);
      r.tax += num(d.tax);
      r.cost += num(d.cost);
      r.margin += num(d.gross_margin);
      r.cash += num(d.cash_sales);
      r.credit += num(d.credit_sales);
    }
    for (const g of data.data?.grns ?? []) {
      const r = byKey.get(g.received_date.slice(0, 7));
      if (r) r.purchases += num(g.total_cost);
    }
    return months;
  }, [data.data, from, today]);

  const totals = rows.reduce(
    (a, r) => ({ net: a.net + r.net, cost: a.cost + r.cost, margin: a.margin + r.margin, tax: a.tax + r.tax, cash: a.cash + r.cash, credit: a.credit + r.credit, purchases: a.purchases + r.purchases }),
    { net: 0, cost: 0, margin: 0, tax: 0, cash: 0, credit: 0, purchases: 0 },
  );
  const hasPurchases = data.data?.grns != null;
  const marginPct = (r: { net: number; margin: number }) => (r.net > 0 ? (r.margin / r.net) * 100 : 0);

  const columns: Column<MonthRow>[] = [
    { key: "label", header: "Month", sortValue: (r) => r.key, cell: (r) => <span className="font-medium">{r.label}</span> },
    { key: "inv", header: "Invoices", align: "right", sortValue: (r) => r.invoices, cell: (r) => int(r.invoices), hideBelow: "md" },
    { key: "gross", header: "Sales incl. tax", align: "right", sortValue: (r) => r.gross, cell: (r) => amount(r.gross), hideBelow: "lg" },
    { key: "net", header: "Net sales", align: "right", sortValue: (r) => r.net, cell: (r) => amount(r.net) },
    ...(seesCost
      ? ([
        { key: "cost", header: "Cost of sales", align: "right", sortValue: (r) => r.cost, cell: (r) => <span className="text-fg-muted">{amount(r.cost)}</span>, hideBelow: "sm" },
        { key: "margin", header: "Gross margin", align: "right", sortValue: (r) => r.margin, cell: (r) => <span className="font-medium">{amount(r.margin)}</span> },
        {
          key: "pct",
          header: "Margin %",
          align: "right",
          sortValue: (r) => marginPct(r),
          cell: (r) => <Badge tone={marginPct(r) >= 12 ? "success" : "warning"}>{pct(marginPct(r), 1)}</Badge>,
          hideBelow: "sm",
        },
        ] satisfies Column<MonthRow>[])
      : []),
    ...(hasPurchases
      ? [{ key: "purch", header: "Purchases", align: "right" as const, sortValue: (r: MonthRow) => r.purchases, cell: (r: MonthRow) => <span className="text-fg-muted">{amount(r.purchases)}</span>, hideBelow: "xl" as const }]
      : []),
  ];

  const figure = (header: string, value: (r: MonthRow) => number): ReportColumn<MonthRow> => ({
    header,
    align: "right",
    cell: (r) => amount(value(r)),
    csv: (r) => value(r).toFixed(2),
    total: amount(rows.reduce((a, r) => a + value(r), 0)),
  });
  const exported: ReportColumn<MonthRow>[] = [
    { header: "Month", cell: (r) => r.label, csv: (r) => r.label, total: "Total" },
    { header: "Invoices", align: "right", cell: (r) => int(r.invoices), csv: (r) => r.invoices, total: int(rows.reduce((a, r) => a + r.invoices, 0)) },
    figure("Sales incl. tax", (r) => r.gross),
    figure("Net sales", (r) => r.net),
    figure("Tax", (r) => r.tax),
    figure("Cash", (r) => r.cash),
    figure("Credit", (r) => r.credit),
    ...(seesCost
      ? [
          figure("Cost of sales", (r) => r.cost),
          figure("Gross margin", (r) => r.margin),
          { header: "Margin %", align: "right" as const, cell: (r: MonthRow) => pct(marginPct(r), 1), csv: (r: MonthRow) => Number(marginPct(r).toFixed(1)), total: pct(marginPct(totals), 1) },
        ]
      : []),
    ...(hasPurchases ? [figure("Purchases", (r) => r.purchases)] : []),
  ];
  // Nothing is exported until the figures have arrived.
  const ready = data.data ? rows : [];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Financial Overview" }]}
        title="Basic Financial Overview"
        description="Trading figures for the last 12 months from posted invoices and GRNs. For statutory figures use the ledger reports."
        actions={<ReportActions filename={`financial-overview-${today ?? ""}`} columns={exported} rows={ready} />}
      />
      <div className="hidden print:block">
        <ReportTable title="Financial overview" subtitle="last 12 months" columns={exported} rows={ready} rowKey={(r) => r.key} />
      </div>
      <div className="print:hidden">
      <QueryGate query={data}>
        <KpiGrid columns={4}>
          <KpiCard label="Net sales (12 months)" value={moneyShort(totals.net)} icon={TrendingUp} note="Excluding tax" />
          {seesCost && <KpiCard label="Gross margin" value={moneyShort(totals.margin)} icon={Percent} tone="success" note={`${pct(marginPct(totals), 1)} of net sales`} />}
          {hasPurchases && <KpiCard label="Purchases (12 months)" value={moneyShort(totals.purchases)} icon={ShoppingCart} tone="info" note="Posted GRNs at cost" />}
          <KpiCard
            label="Cash vs credit sales"
            value={`${pct((totals.cash / Math.max(1, totals.cash + totals.credit)) * 100)} cash`}
            icon={Wallet}
            tone="accent"
            note={`${moneyShort(totals.cash)} cash · ${moneyShort(totals.credit)} credit`}
          />
        </KpiGrid>
        <Card className="mb-4">
          <CardHeader
            title="Monthly trading"
            description={seesCost ? "Net sales against cost of sales and purchases" : "Net sales against purchases"}
            actions={
              <Legend
                items={[
                  { label: "Net sales", color: "var(--chart-1)" },
                  ...(seesCost ? [{ label: "Cost of sales", color: "var(--chart-4)" }] : []),
                  ...(hasPurchases ? [{ label: "Purchases", color: "var(--chart-2)" }] : []),
                ]}
              />
            }
          />
          <CardBody>
            <ColumnChart
              ariaLabel="Monthly trading figures"
              labels={rows.map((r) => r.label)}
              series={[
                { name: "Net sales", color: "var(--chart-1)", data: rows.map((r) => r.net) },
                ...(seesCost ? [{ name: "Cost of sales", color: "var(--chart-4)", data: rows.map((r) => r.cost) }] : []),
                ...(hasPurchases ? [{ name: "Purchases", color: "var(--chart-2)", data: rows.map((r) => r.purchases) }] : []),
              ]}
            />
          </CardBody>
        </Card>
        <div className="grid grid-cols-1 gap-4 xl:grid-cols-3">
          <Card className="xl:col-span-2">
            <CardHeader title="Month by month" />
            <DataTable report rows={rows} columns={columns} rowKey={(r) => r.key} initialSort={{ key: "label", dir: "desc" }} pageSize={20} caption="Monthly trading summary" />
          </Card>
          <Card>
            <CardHeader title="Tax and payment mix" description="Output tax on posted invoices" />
            <CardBody>
              <dl className="space-y-2 text-[13px]">
                <div className="flex justify-between">
                  <dt className="text-fg-muted">Output tax (12 months)</dt>
                  <dd className="tnum">{amount(totals.tax)}</dd>
                </div>
                <div className="flex justify-between">
                  <dt className="text-fg-muted">
                    <StatusBadge status="cash" />
                  </dt>
                  <dd className="tnum">{amount(totals.cash)}</dd>
                </div>
                <div className="flex justify-between">
                  <dt className="text-fg-muted">
                    <StatusBadge status="credit" />
                  </dt>
                  <dd className="tnum">{amount(totals.credit)}</dd>
                </div>
              </dl>
              <Notice tone="info" icon={Info} className="mt-4">
                Tax is calculated by the server from the configured tax rates. Use the tax reports for returns.
              </Notice>
            </CardBody>
          </Card>
        </div>
        {seesCost && <p className="mt-3 text-[12px] text-fg-subtle">Cost of sales is the weighted average cost recorded when each invoice was posted.</p>}
      </QueryGate>
      </div>
    </>
  );
}
