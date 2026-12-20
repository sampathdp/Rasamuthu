"use client";

import { Eye, FileClock, Pencil, Plus, Receipt, TrendingUp, Wallet } from "lucide-react";
import { useMemo, useState } from "react";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput, Select } from "@/components/ui/form";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { api, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useReps } from "@/lib/api/resources";
import type { SalesInvoice, SalesSummaryRow } from "@/lib/api/types";
import { amount, date, int, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import { useHashRoute } from "@/lib/use-hash-route";
import { InvoiceDocument, isEditable } from "./invoice-document";
import { InvoiceEditor } from "./invoice-editor";

/** At most this many invoices are loaded for one set of filters. */
const LIST_LIMIT = 1000;

export function useInvoice(id: string | undefined) {
  return useQuery<SalesInvoice>(id ? `${PATHS.invoices}:${id}` : null, async () => (await api.get<{ data: SalesInvoice }>(`${PATHS.invoices}/${id}`)).data);
}

export function InvoicesView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  const { can } = useSession();

  if (view === "new" && can("sales.invoices.create"))
    return <InvoiceEditor key={`new-${id ?? ""}`} presetCustomerId={id} onExit={() => go("")} onSaved={(i) => go(`view/${i.id}`)} />;
  if (view === "edit" && id && can("sales.invoices.edit"))
    return <InvoiceEdit key={`edit-${id}`} id={id} onExit={() => go(`view/${id}`)} onSaved={(i) => go(`view/${i.id}`)} />;
  if ((view === "view" || view === "edit") && id) return <InvoiceDetail key={id} id={id} onBack={() => go("")} />;
  return <InvoiceList go={go} mode="all" />;
}

function InvoiceDetail({ id, onBack }: { id: string; onBack: () => void }) {
  const invoice = useInvoice(id);
  return <QueryGate query={invoice}>{invoice.data && <InvoiceDocument invoice={invoice.data} onBack={onBack} />}</QueryGate>;
}

function InvoiceEdit({ id, onExit, onSaved }: { id: string; onExit: () => void; onSaved: (i: SalesInvoice) => void }) {
  const invoice = useInvoice(id);
  return (
    <QueryGate query={invoice}>
      {invoice.data &&
        (invoice.data.status === "draft" || invoice.data.status === "posted" ? (
          <InvoiceEditor invoice={invoice.data} onExit={onExit} onSaved={onSaved} />
        ) : (
          <InvoiceDocument invoice={invoice.data} onBack={onExit} />
        ))}
    </QueryGate>
  );
}

/** Month-to-date posted sales by day, from the sales summary report. */
function useSalesByDay(from: string | null, to: string | null, enabled: boolean) {
  return useQuery<SalesSummaryRow[]>(enabled && from && to ? `${PATHS.reports}:sales-by-day:${from}:${to}` : null, async () => {
    const res = await api.get<{ data: { rows: SalesSummaryRow[] } }>("reports/sales-summary", { date_from: from, date_to: to, group_by: "day" });
    return res.data.rows;
  });
}

/** Shared list for "Sales Invoices" (all statuses) and "Invoice History" (posted only). */
export function InvoiceList({ go, mode }: { go: (h: string) => void; mode: "all" | "history" }) {
  const { can } = useSession();
  const reps = useReps();
  const today = useToday();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [saleType, setSaleType] = useState("");
  const [payment, setPayment] = useState("");
  const [rep, setRep] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = {
    status: mode === "history" ? "posted" : status || undefined,
    payment_status: payment || undefined,
    sales_representative_id: rep || undefined,
    date_from: from || undefined,
    date_to: to || undefined,
  };
  const invoices = useQuery<SalesInvoice[]>(`${PATHS.invoices}:list:${JSON.stringify(filters)}`, () =>
    fetchAll<SalesInvoice>(PATHS.invoices, filters, 100, LIST_LIMIT / 100),
  );

  const monthStart = today ? `${today.slice(0, 8)}01` : null;
  const byDay = useSalesByDay(monthStart, today, can("reports.sales.view"));
  const counts = useQuery(`${PATHS.invoices}:counts`, async () => {
    const total = (query: Record<string, string>) => api.get<{ meta: { total: number } }>(PATHS.invoices, { ...query, per_page: 1 }).then((r) => r.meta.total);
    const [drafts, unpaid, partial] = await Promise.all([total({ status: "draft" }), total({ status: "posted", payment_status: "unpaid" }), total({ status: "posted", payment_status: "partial" })]);
    return { drafts, open: unpaid + partial };
  });

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (invoices.data ?? []).filter(
      (i) =>
        (!t || [i.invoice_number, i.customer?.name ?? "", i.customer?.code ?? ""].some((f) => f.toLowerCase().includes(t))) &&
        (!saleType || i.sale_type === saleType),
    );
  }, [invoices.data, q, saleType]);

  const todayRow = byDay.data?.find((r) => r.group_key === today);
  const mtd = (byDay.data ?? []).reduce((a, r) => ({ total: a.total + num(r.gross_sales), count: a.count + r.invoice_count }), { total: 0, count: 0 });
  const filtersOn = !!(q || status || saleType || payment || rep || from || to);
  const filteredTotal = rows.reduce((a, i) => a + (i.status === "posted" ? num(i.grand_total) : 0), 0);
  const drafts = counts.data?.drafts ?? 0;

  const columns: Column<SalesInvoice>[] = [
    { key: "number", header: "Invoice no.", sortValue: (i) => i.invoice_number, cell: (i) => <span className="font-mono text-[12px] font-medium text-accent">{i.invoice_number}</span> },
    {
      key: "customer",
      header: "Customer",
      sortValue: (i) => i.customer?.name ?? "",
      cell: (i) => (
        <div className="min-w-[170px]">
          <div className="font-medium">{i.customer?.name}</div>
          <div className="font-mono text-[11px] text-fg-subtle">{i.customer?.code}</div>
        </div>
      ),
    },
    { key: "date", header: "Date", sortValue: (i) => i.invoice_date + i.invoice_number, cell: (i) => <span className="tnum">{date(i.invoice_date)}</span> },
    { key: "rep", header: "Sales rep", sortValue: (i) => i.sales_representative?.name ?? "", cell: (i) => i.sales_representative?.name ?? <span className="text-fg-subtle">—</span>, hideBelow: "lg" },
    { key: "type", header: "Sale", sortValue: (i) => i.sale_type, cell: (i) => <StatusBadge status={i.sale_type} />, hideBelow: "md" },
    { key: "total", header: "Total (LKR)", align: "right", sortValue: (i) => num(i.grand_total), cell: (i) => <span className="font-medium">{amount(num(i.grand_total))}</span> },
    {
      key: "balance",
      header: "Balance",
      align: "right",
      sortValue: (i) => (i.status === "posted" ? num(i.balance_due) : 0),
      cell: (i) =>
        i.status === "posted" && num(i.balance_due) > 0 ? <span className="text-warning">{amount(num(i.balance_due))}</span> : <span className="text-fg-subtle">—</span>,
      hideBelow: "xl",
    },
    {
      key: "status",
      header: "Status",
      sortValue: (i) => i.status,
      cell: (i) => <StatusBadge status={i.status === "posted" && i.payment_status !== "unpaid" ? i.payment_status : i.status} />,
    },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (i) => (
        <div className="flex justify-end gap-1">
          {can("sales.invoices.edit") && isEditable(i) && (
            <Button
              size="sm"
              variant="ghost"
              icon={Pencil}
              aria-label={`Edit ${i.invoice_number}`}
              onClick={(e) => {
                e.stopPropagation();
                go(`edit/${i.id}`);
              }}
            >
              <span className="hidden xl:inline">Edit</span>
            </Button>
          )}
          <Button
            size="sm"
            variant="ghost"
            icon={Eye}
            aria-label={`View ${i.invoice_number}`}
            onClick={(e) => {
              e.stopPropagation();
              go(`view/${i.id}`);
            }}
          >
            <span className="hidden xl:inline">View</span>
          </Button>
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Sales" }, { label: mode === "all" ? "Sales Invoices" : "Invoice History" }]}
        title={mode === "all" ? "Sales Invoices" : "Invoice History"}
        description={
          mode === "all"
            ? "Create, post and print customer invoices from the web and the mobile app. Drafts do not affect stock until posted."
            : "Posted invoices from the web ERP and the mobile app."
        }
        actions={
          can("sales.invoices.create") ? (
            <Button variant="primary" icon={Plus} onClick={() => go("new")}>
              New invoice
            </Button>
          ) : undefined
        }
      />

      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {can("reports.sales.view") && (
          <>
            <StatCard label="Today's sales" value={moneyShort(num(todayRow?.gross_sales))} icon={Receipt} note={`${todayRow?.invoice_count ?? 0} posted invoices`} />
            <StatCard label="This month" value={moneyShort(mtd.total)} icon={TrendingUp} tone="success" note={`${mtd.count} posted invoices`} />
          </>
        )}
        <StatCard label="Open invoices" value={int(counts.data?.open ?? 0)} icon={Wallet} tone="warning" note="Posted, not fully paid" />
        <StatCard label="Drafts" value={int(drafts)} icon={FileClock} tone={drafts ? "warning" : "success"} note={drafts ? "Awaiting posting" : "Nothing pending"} />
      </div>

      <Card>
        <Toolbar right={<span className="tnum">{rows.length} invoices · {moneyShort(filteredTotal)} posted</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Invoice no., customer…" className="sm:w-60" label="Search invoices" />
          {mode === "all" && (
            <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
              <option value="">Any status</option>
              <option value="draft">Draft</option>
              <option value="posted">Posted</option>
              <option value="cancelled">Cancelled</option>
              <option value="reversed">Reversed</option>
            </Select>
          )}
          <Select aria-label="Filter by sale type" value={saleType} onChange={(e) => setSaleType(e.target.value)} className="sm:w-32">
            <option value="">Cash & credit</option>
            <option value="cash">Cash</option>
            <option value="credit">Credit</option>
          </Select>
          <Select aria-label="Filter by payment status" value={payment} onChange={(e) => setPayment(e.target.value)} className="sm:w-32">
            <option value="">Any payment</option>
            <option value="unpaid">Unpaid</option>
            <option value="partial">Partly paid</option>
            <option value="paid">Paid</option>
          </Select>
          <Select aria-label="Filter by sales representative" value={rep} onChange={(e) => setRep(e.target.value)} className="sm:w-44">
            <option value="">All sales reps</option>
            {(reps.data ?? []).map((r) => (
              <option key={r.id} value={r.id}>
                {r.name}
              </option>
            ))}
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
          {filtersOn && (
            <Button
              variant="ghost"
              size="sm"
              onClick={() => {
                setQ("");
                setStatus("");
                setSaleType("");
                setPayment("");
                setRep("");
                setFrom("");
                setTo("");
              }}
            >
              Clear filters
            </Button>
          )}
        </Toolbar>
        <QueryGate query={invoices}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(i) => i.id}
            onRowClick={(i) => go(`view/${i.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Sales invoices"
            empty={
              <EmptyState
                icon={Receipt}
                title={filtersOn ? "No invoices match these filters" : "No invoices yet"}
                description={filtersOn ? "Adjust or clear the filters." : "Create the first invoice for a customer."}
              />
            }
          />
        </QueryGate>
        {invoices.data?.length === LIST_LIMIT && (
          <p className="border-t border-border px-4 py-2 text-[12px] text-fg-subtle">Showing the latest {int(LIST_LIMIT)} invoices. Narrow the dates to see older ones.</p>
        )}
      </Card>
    </>
  );
}
