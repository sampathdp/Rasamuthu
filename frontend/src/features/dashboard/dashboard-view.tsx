"use client";

import { AlertTriangle, ArrowRight, Boxes, CalendarDays, ClipboardList, Package, Plus, Receipt, TrendingDown, TrendingUp, Users, Wallet } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { ColumnChart, Donut, Legend, Meter } from "@/components/charts/charts";
import { StatusBadge } from "@/components/ui/badge";
import { ButtonLink } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { PageHeader, StatCard } from "@/components/ui/page";
import { EmptyState, PageSkeleton } from "@/components/ui/states";
import { api, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useAging, useBalances, useCategories, useCustomers, useProducts } from "@/lib/api/resources";
import type { GoodsReceivedNote, SalesInvoice, SalesSummaryRow } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { addDays, amount, date, int, monthLabel, moneyShort, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import { stockLevel } from "@/features/products/products-view";

const CHART_COLORS = ["var(--chart-1)", "var(--chart-2)", "var(--chart-3)", "var(--chart-4)", "var(--chart-5)", "var(--chart-6)", "var(--fg-subtle)"];

/** The first day of the month `back` months before the month of `iso`. */
function monthStart(iso: string, back: number): string {
  const d = new Date(Date.UTC(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1 - back, 1));
  return d.toISOString().slice(0, 10);
}

function longDate(iso: string): string {
  return new Date(`${iso}T00:00:00`).toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
}

export function DashboardView() {
  const today = useToday();
  const { can, user } = useSession();
  const [range, setRange] = useState<"30d" | "12m">("12m");

  const canSales = can("reports.sales.view");
  const canStock = can("inventory.view");
  const canPurchasing = can("purchasing.view");
  const canInvoices = can("sales.invoices.view");
  const canProducts = can("master_data.products.view");
  const canCustomers = can("master_data.customers.view");
  const canReceivables = can("reports.receivables.view");

  const from12 = today ? monthStart(today, 11) : null;
  const sales = useQuery<SalesSummaryRow[]>(canSales && from12 && today ? `${PATHS.reports}:sales-by-day:${from12}:${today}` : null, async () => {
    const res = await api.get<{ data: { rows: SalesSummaryRow[] } }>("reports/sales-summary", { date_from: from12, date_to: today, group_by: "day" });
    return res.data.rows;
  });
  const purchases = useQuery<GoodsReceivedNote[]>(canPurchasing && from12 && today ? `${PATHS.grns}:posted:${from12}:${today}` : null, () =>
    fetchAll<GoodsReceivedNote>(PATHS.grns, { status: "posted", date_from: from12, date_to: today }, 100, 50),
  );
  const recentInvoices = useQuery<SalesInvoice[]>(canInvoices ? `${PATHS.invoices}:recent` : null, async () => (await api.get<{ data: SalesInvoice[] }>(PATHS.invoices, { per_page: 6 })).data);
  const recentGrns = useQuery<GoodsReceivedNote[]>(canPurchasing ? `${PATHS.grns}:recent` : null, async () => (await api.get<{ data: GoodsReceivedNote[] }>(PATHS.grns, { per_page: 5, sort: "-created_at" })).data);
  const products = useProducts();
  const categories = useCategories();
  const customers = useCustomers();
  const balances = useBalances(canStock);
  const aging = useAging(today ?? "", canReceivables && !!today);

  const salesFigures = useMemo(() => {
    if (!today) return null;
    const byDay = new Map((sales.data ?? []).map((r) => [r.group_key ?? "", r]));
    const total = (fromIso: string, toIso: string) => {
      let sum = 0;
      let count = 0;
      for (const [d, r] of byDay) {
        if (d >= fromIso && d <= toIso) {
          sum += num(r.gross_sales);
          count += r.invoice_count;
        }
      }
      return { total: sum, count };
    };
    const thisMonth = monthStart(today, 0);
    const prevMonth = monthStart(today, 1);
    const prevSameDay = addDays(prevMonth, Number(today.slice(8, 10)) - 1);
    const months = Array.from({ length: 12 }, (_, i) => {
      const start = monthStart(today, 11 - i);
      const end = addDays(monthStart(today, 10 - i), -1);
      return { key: start.slice(0, 7), label: monthLabel(Number(start.slice(0, 4)), Number(start.slice(5, 7)) - 1), sales: total(start, end).total, purchases: 0 };
    });
    const monthIndex = new Map(months.map((m) => [m.key, m]));
    for (const g of purchases.data ?? []) {
      const m = monthIndex.get(g.received_date.slice(0, 7));
      if (m) m.purchases += num(g.total_cost);
    }
    const days = Array.from({ length: 30 }, (_, i) => {
      const d = addDays(today, i - 29);
      return { label: `${d.slice(8, 10)}/${d.slice(5, 7)}`, sales: num(byDay.get(d)?.gross_sales) };
    });
    return {
      today: total(today, today),
      yesterday: total(addDays(today, -1), addDays(today, -1)),
      mtd: total(thisMonth, today),
      prevMtd: total(prevMonth, prevSameDay < thisMonth ? prevSameDay : addDays(thisMonth, -1)),
      months,
      days,
    };
  }, [today, sales.data, purchases.data]);

  const stock = useMemo(() => {
    const qtyBy = new Map<string, number>();
    const valueBy = new Map<string, number>();
    for (const b of balances.data ?? []) {
      qtyBy.set(b.product_id, (qtyBy.get(b.product_id) ?? 0) + num(b.quantity));
      valueBy.set(b.product_id, (valueBy.get(b.product_id) ?? 0) + num(b.total_value));
    }
    const tracked = (products.data ?? []).filter((p) => p.status === "active" && p.is_stock_tracked);
    const levels = { ok: 0, low: 0, out: 0 };
    const low: { id: string; name: string; unit: string; qty: number; reorder: number }[] = [];
    for (const p of tracked) {
      const q = qtyBy.get(p.id) ?? 0;
      const reorder = num(p.reorder_level);
      const level = stockLevel(q, reorder);
      levels[level]++;
      if (level !== "ok") low.push({ id: p.id, name: p.name, unit: p.base_unit?.code ?? "", qty: q, reorder });
    }
    low.sort((a, b) => a.qty / Math.max(1, a.reorder) - b.qty / Math.max(1, b.reorder));
    const catName = new Map((categories.data ?? []).map((c) => [c.id, c.name]));
    const byCat = new Map<string, number>();
    for (const p of products.data ?? []) {
      const v = valueBy.get(p.id) ?? 0;
      if (v) byCat.set(p.category?.id ?? "", (byCat.get(p.category?.id ?? "") ?? 0) + v);
    }
    const catRows = [...byCat.entries()].sort((a, b) => b[1] - a[1]);
    const donut = catRows.slice(0, 6).map(([id, v], i) => ({ label: catName.get(id) ?? "Uncategorised", value: v, color: CHART_COLORS[i] }));
    const rest = catRows.slice(6).reduce((a, [, v]) => a + v, 0);
    if (rest > 0) donut.push({ label: "Other", value: rest, color: CHART_COLORS[6] });
    const value = [...valueBy.values()].reduce((a, v) => a + v, 0);
    return { levels, low, donut, value, tracked: tracked.length };
  }, [balances.data, products.data, categories.data]);

  const receivables = useMemo(() => {
    const rows = aging.data?.rows ?? [];
    const total = rows.reduce((a, r) => a + num(r.total_due), 0);
    const notDue = rows.reduce((a, r) => a + num(r.not_due), 0);
    const over90 = rows.reduce((a, r) => a + num(r.days_over_90), 0);
    const overLimit = rows.filter((r) => num(r.credit_limit) > 0 && num(r.total_due) > num(r.credit_limit)).length;
    return { total, overdue: total - notDue, over90, overLimit, customers: rows.filter((r) => num(r.total_due) !== 0).length };
  }, [aging.data]);

  if (!today || !salesFigures) return <PageSkeleton />;

  const f = salesFigures;
  const mtdChange = f.prevMtd.total > 0 ? ((f.mtd.total - f.prevMtd.total) / f.prevMtd.total) * 100 : null;
  const activeCustomers = (customers.data ?? []).filter((c) => c.status === "active").length;

  return (
    <>
      <PageHeader
        title={user ? `Welcome, ${user.name.split(" ")[0]}` : "Dashboard"}
        description={
          <span className="inline-flex items-center gap-1.5">
            <CalendarDays className="size-3.5" aria-hidden /> {longDate(today)}
          </span>
        }
        actions={
          <>
            {can("purchasing.create") && (
              <ButtonLink href="/purchasing/grn#new" icon={ClipboardList}>
                New GRN
              </ButtonLink>
            )}
            {can("sales.invoices.create") && (
              <ButtonLink href="/sales/invoices#new" variant="primary" icon={Plus}>
                New invoice
              </ButtonLink>
            )}
          </>
        }
      />

      {/* KPIs */}
      <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
        {canSales && (
          <>
            <StatCard
              label="Today's sales"
              value={moneyShort(f.today.total)}
              icon={Receipt}
              note={
                <>
                  {int(f.today.count)} invoice{f.today.count === 1 ? "" : "s"} · yesterday {moneyShort(f.yesterday.total)}
                </>
              }
            />
            <StatCard
              label="Sales this month"
              value={moneyShort(f.mtd.total)}
              icon={mtdChange !== null && mtdChange < 0 ? TrendingDown : TrendingUp}
              tone={mtdChange !== null && mtdChange < 0 ? "warning" : "success"}
              note={
                mtdChange === null ? (
                  `${int(f.mtd.count)} invoices`
                ) : (
                  <span>
                    <span className={mtdChange >= 0 ? "text-success" : "text-danger"}>
                      {mtdChange >= 0 ? "▲" : "▼"} {Math.abs(mtdChange).toFixed(1)}%
                    </span>{" "}
                    vs same period last month
                  </span>
                )
              }
            />
          </>
        )}
        {canStock && <StatCard label="Stock value (at cost)" value={moneyShort(stock.value)} icon={Wallet} tone="info" note={`${int(stock.tracked)} stock-tracked products`} />}
        {canProducts && (
          <StatCard
            label="Total products"
            value={int(products.data?.length ?? 0)}
            icon={Package}
            tone={stock.low.length ? "warning" : "success"}
            note={
              !canStock ? (
                `${(products.data ?? []).filter((p) => p.status === "active").length} active`
              ) : stock.low.length ? (
                <Link href="/inventory/stock#low" className="text-warning hover:underline">
                  {stock.low.length} at or below reorder level
                </Link>
              ) : (
                "All above reorder level"
              )
            }
          />
        )}
        {canCustomers && <StatCard label="Total customers" value={int(customers.data?.length ?? 0)} icon={Users} note={`${activeCustomers} active`} />}
        {canReceivables && !canCustomers && (
          <StatCard label="Receivables" value={moneyShort(receivables.total)} icon={Wallet} tone="warning" note={`${moneyShort(receivables.overdue)} overdue`} />
        )}
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
        {canSales && (
          <Card className={canStock ? "xl:col-span-2" : "xl:col-span-3"}>
            <CardHeader
              title="Sales performance"
              description={range === "12m" ? "Posted sales and purchases by month, last 12 months" : "Posted sales by day, last 30 days"}
              actions={
                <div role="tablist" aria-label="Chart range" className="flex rounded-lg border border-border bg-surface-2 p-0.5 text-[12px]">
                  {(
                    [
                      ["30d", "30 days"],
                      ["12m", "12 months"],
                    ] as const
                  ).map(([k, l]) => (
                    <button
                      key={k}
                      role="tab"
                      aria-selected={range === k}
                      onClick={() => setRange(k)}
                      className={cn("rounded-md px-2.5 py-1 font-medium transition-colors", range === k ? "bg-surface text-fg shadow-sm" : "text-fg-muted hover:text-fg")}
                    >
                      {l}
                    </button>
                  ))}
                </div>
              }
            />
            <CardBody>
              <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <Legend
                  items={
                    range === "12m" && canPurchasing
                      ? [
                          { label: "Sales", color: "var(--chart-1)" },
                          { label: "Purchases (GRN)", color: "var(--chart-2)" },
                        ]
                      : [{ label: "Sales", color: "var(--chart-1)" }]
                  }
                />
                <span className="text-[12px] text-fg-muted tnum">
                  {range === "12m"
                    ? `12-month sales ${moneyShort(f.months.reduce((a, m) => a + m.sales, 0))}`
                    : `30-day sales ${moneyShort(f.days.reduce((a, m) => a + m.sales, 0))}`}
                </span>
              </div>
              {range === "12m" ? (
                <ColumnChart
                  ariaLabel="Monthly sales and purchases for the last 12 months"
                  labels={f.months.map((m) => m.label)}
                  series={[
                    { name: "Sales", color: "var(--chart-1)", data: f.months.map((m) => m.sales) },
                    ...(canPurchasing ? [{ name: "Purchases", color: "var(--chart-2)", data: f.months.map((m) => m.purchases) }] : []),
                  ]}
                />
              ) : (
                <ColumnChart ariaLabel="Daily sales for the last 30 days" labels={f.days.map((d) => d.label)} series={[{ name: "Sales", color: "var(--chart-1)", data: f.days.map((d) => d.sales) }]} />
              )}
            </CardBody>
          </Card>
        )}

        {canStock && (
          <Card className={canSales ? "" : "xl:col-span-3"}>
            <CardHeader
              title="Stock summary"
              description="Value at average cost, by category"
              actions={
                <Link href="/inventory/stock" className="text-[13px] font-medium text-accent hover:underline">
                  View stock
                </Link>
              }
            />
            <CardBody>
              {stock.donut.length ? (
                <Donut data={stock.donut} centerValue={moneyShort(stock.value)} centerLabel="Stock value" format={(n) => moneyShort(n)} />
              ) : (
                <EmptyState icon={Boxes} title="No stock on hand" description="Post a GRN to receive goods." />
              )}
              <div className="mt-5 grid grid-cols-3 gap-2 text-center">
                {(
                  [
                    ["In stock", stock.levels.ok, "text-success"],
                    ["Low", stock.levels.low, "text-warning"],
                    ["Out", stock.levels.out, "text-danger"],
                  ] as const
                ).map(([l, n, c]) => (
                  <div key={l} className="rounded-lg border border-border px-2 py-2">
                    <div className={cn("font-display text-lg font-semibold tnum", c)}>{n}</div>
                    <div className="text-[12px] text-fg-muted">{l}</div>
                  </div>
                ))}
              </div>
            </CardBody>
          </Card>
        )}
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
        {canInvoices && (
          <Card className="xl:col-span-2">
            <CardHeader
              title="Recent invoices"
              actions={
                <Link href="/sales/invoices" className="inline-flex items-center gap-1 text-[13px] font-medium text-accent hover:underline">
                  All invoices <ArrowRight className="size-3.5" />
                </Link>
              }
            />
            {recentInvoices.data && recentInvoices.data.length === 0 ? (
              <EmptyState icon={Receipt} title="No invoices yet" />
            ) : (
              <div className="relative overflow-x-auto">
                <table className="w-full text-[13px]">
                  <thead>
                    <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">
                      <th className="px-4 py-2">Invoice</th>
                      <th className="px-4 py-2">Customer</th>
                      <th className="hidden px-4 py-2 md:table-cell">Date</th>
                      <th className="px-4 py-2 text-right">Total (LKR)</th>
                      <th className="hidden px-4 py-2 sm:table-cell">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {(recentInvoices.data ?? []).map((i) => (
                      <tr key={i.id} className="border-b border-border last:border-0 hover:bg-surface-2">
                        <td className="px-4 py-2.5">
                          <Link href={`/sales/invoices#view/${i.id}`} className="font-mono text-[12px] text-accent hover:underline">
                            {i.invoice_number}
                          </Link>
                        </td>
                        <td className="max-w-[220px] truncate px-4 py-2.5">{i.customer?.name}</td>
                        <td className="hidden px-4 py-2.5 text-fg-muted tnum md:table-cell">{date(i.invoice_date)}</td>
                        <td className="px-4 py-2.5 text-right font-medium tnum">{amount(num(i.grand_total))}</td>
                        <td className="hidden px-4 py-2.5 sm:table-cell">
                          <StatusBadge status={i.status} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>
        )}

        {canStock && canProducts && (
          <Card>
            <CardHeader
              title="Low-stock products"
              description="At or below reorder level"
              actions={
                can("purchasing.create") ? (
                  <Link href="/purchasing/grn#new" className="text-[13px] font-medium text-accent hover:underline">
                    Receive stock
                  </Link>
                ) : undefined
              }
            />
            {stock.low.length === 0 ? (
              <EmptyState icon={Boxes} title="No low-stock products" description="Every active product is above its reorder level." />
            ) : (
              <ul className="divide-y divide-border">
                {stock.low.slice(0, 6).map((p) => (
                  <li key={p.id} className="px-4 py-2.5">
                    <div className="flex items-center justify-between gap-3 text-[13px]">
                      <span className="min-w-0 truncate font-medium">{p.name}</span>
                      <span className={cn("shrink-0 tnum", p.qty <= 0 ? "text-danger" : "text-warning")}>
                        {qty(p.qty)} / {qty(p.reorder)} {p.unit}
                      </span>
                    </div>
                    <div className="mt-1.5">
                      <Meter value={Math.max(p.qty, 0)} max={Math.max(p.reorder * 2, 1)} tone={p.qty <= 0 ? "danger" : "warning"} label={`${p.name} stock against reorder level`} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        )}
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
        {canPurchasing && (
          <Card className="xl:col-span-2">
            <CardHeader
              title="Recent goods received"
              actions={
                <Link href="/purchasing/grn" className="inline-flex items-center gap-1 text-[13px] font-medium text-accent hover:underline">
                  All GRNs <ArrowRight className="size-3.5" />
                </Link>
              }
            />
            {recentGrns.data && recentGrns.data.length === 0 ? (
              <EmptyState icon={ClipboardList} title="No GRNs yet" />
            ) : (
              <ul className="divide-y divide-border">
                {(recentGrns.data ?? []).map((g) => (
                  <li key={g.id}>
                    <Link href={`/purchasing/grn#view/${g.id}`} className="flex items-center gap-3 px-4 py-2.5 text-[13px] hover:bg-surface-2">
                      <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-success-soft text-success">
                        <ClipboardList className="size-4" aria-hidden />
                      </span>
                      <div className="min-w-0 flex-1">
                        <div className="truncate font-medium">{g.supplier?.name}</div>
                        <div className="text-[12px] text-fg-muted">
                          <span className="font-mono">{g.grn_number}</span> · {g.warehouse?.name} · {date(g.received_date)}
                        </div>
                      </div>
                      <div className="text-right">
                        <div className="font-medium tnum">{amount(num(g.total_cost))}</div>
                        <StatusBadge status={g.status} />
                      </div>
                    </Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        )}

        {canReceivables && (
          <Card>
            <CardHeader
              title="Receivables"
              description="Open balances on posted invoices"
              actions={
                <Link href="/finance/outstanding" className="text-[13px] font-medium text-accent hover:underline">
                  Details
                </Link>
              }
            />
            <CardBody>
              <dl className="space-y-2 text-[13px]">
                <div className="flex justify-between">
                  <dt className="text-fg-muted">Total outstanding</dt>
                  <dd className="font-medium tnum">{amount(receivables.total)}</dd>
                </div>
                <div className="flex justify-between">
                  <dt className="text-fg-muted">Overdue</dt>
                  <dd className="tnum text-warning">{amount(receivables.overdue)}</dd>
                </div>
                <div className="flex justify-between">
                  <dt className="text-fg-muted">Over 90 days</dt>
                  <dd className="tnum text-danger">{amount(receivables.over90)}</dd>
                </div>
                <div className="flex justify-between border-t border-border pt-2">
                  <dt className="text-fg-muted">Customers with a balance</dt>
                  <dd className="tnum">{int(receivables.customers)}</dd>
                </div>
              </dl>
              <div className="mt-3">
                <Meter value={receivables.overdue} max={Math.max(receivables.total, 1)} tone="warning" label="Overdue share of receivables" />
              </div>
              {receivables.overLimit > 0 && (
                <p className="mt-3 inline-flex items-center gap-1.5 text-[12px] text-danger">
                  <AlertTriangle className="size-3.5" aria-hidden /> {receivables.overLimit} customer{receivables.overLimit === 1 ? " is" : "s are"} over their credit limit
                </p>
              )}
            </CardBody>
          </Card>
        )}
      </div>
    </>
  );
}
