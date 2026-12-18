"use client";

import { AlertTriangle, ArrowLeft, FileText, HandCoins, Landmark } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { PeriodFilter, ReportActions, ReportTable, type Period, type ReportColumn } from "@/components/erp/report";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { SearchInput } from "@/components/ui/form";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { SupplierPayable, SupplierStatement } from "@/lib/api/types";
import { amount, date, label, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { useToday } from "@/lib/use-today";

export function PayablesView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  if (view === "statement" && id) return <StatementView key={id} supplierId={id} onBack={() => go("")} />;
  return <PayablesList go={go} />;
}

/* ───────────────────────────── payables list ───────────────────────────── */

function PayablesList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const [q, setQ] = useState("");
  const payables = useQuery<{ rows: SupplierPayable[]; total: string }>(PATHS.payables, async () => {
    const res = await api.get<{ data: SupplierPayable[]; meta?: { total_balance?: string } }>(PATHS.payables);
    return { rows: res.data, total: res.meta?.total_balance ?? "0" };
  });

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (payables.data?.rows ?? []).filter((r) => !t || `${r.supplier.name} ${r.supplier.code}`.toLowerCase().includes(t));
  }, [payables.data, q]);
  const overdue = rows.reduce((a, r) => a + num(r.overdue_total), 0);
  const owing = rows.filter((r) => num(r.balance) > 0).length;

  const columns: Column<SupplierPayable>[] = [
    {
      key: "supplier",
      header: "Supplier",
      sortValue: (r) => r.supplier.name ?? "",
      cell: (r) => (
        <div>
          <div className="font-medium">{r.supplier.name}</div>
          <div className="font-mono text-[11px] text-fg-subtle">{r.supplier.code}</div>
        </div>
      ),
    },
    { key: "open", header: "Open invoices", align: "right", hideBelow: "md", sortValue: (r) => r.open_invoices, cell: (r) => r.open_invoices },
    { key: "openTotal", header: "Open total", align: "right", hideBelow: "lg", sortValue: (r) => num(r.open_total), cell: (r) => amount(num(r.open_total)) },
    {
      key: "overdue",
      header: "Overdue",
      align: "right",
      sortValue: (r) => num(r.overdue_total),
      cell: (r) => <span className={num(r.overdue_total) > 0 ? "font-medium text-danger" : "text-fg-subtle"}>{num(r.overdue_total) > 0 ? amount(num(r.overdue_total)) : "—"}</span>,
    },
    {
      key: "balance",
      header: "Balance owed (LKR)",
      align: "right",
      sortValue: (r) => num(r.balance),
      cell: (r) => <span className="font-medium">{num(r.balance) < 0 ? `${amount(-num(r.balance))} advance` : amount(num(r.balance))}</span>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (r) => (
        <div className="flex justify-end gap-1">
          {can("purchasing.payments.create") && num(r.balance) > 0 && (
            <Link
              href={`/purchasing/payments#new/${r.supplier.id}`}
              onClick={(e) => e.stopPropagation()}
              className="inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-[13px] font-medium text-accent hover:bg-accent-soft"
            >
              <HandCoins className="size-4" aria-hidden /> Pay
            </Link>
          )}
          <Button
            size="sm"
            variant="ghost"
            icon={FileText}
            onClick={(e) => {
              e.stopPropagation();
              go(`statement/${r.supplier.id}`);
            }}
          >
            Statement
          </Button>
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Supplier Payables" }]}
        title="Supplier Payables"
        description="What the business owes each supplier, from the supplier ledger. Open a statement for the full history."
      />
      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Total payable" value={moneyShort(num(payables.data?.total))} icon={Landmark} tone="info" note={`${owing} supplier${owing === 1 ? "" : "s"} owed`} />
        <StatCard label="Overdue" value={moneyShort(overdue)} icon={AlertTriangle} tone={overdue > 0 ? "danger" : "success"} note={overdue > 0 ? "Past the invoice due date" : "Nothing overdue"} />
      </div>
      <Card>
        <Toolbar right={<span className="tnum">{rows.length} suppliers</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Supplier name or code…" className="sm:w-64" label="Search suppliers" />
        </Toolbar>
        <QueryGate query={payables}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.supplier.id}
            onRowClick={(r) => go(`statement/${r.supplier.id}`)}
            initialSort={{ key: "balance", dir: "desc" }}
            caption="Supplier payables"
            empty={<EmptyState icon={Landmark} title="No supplier owes or is owed" description="Balances appear here after a supplier invoice or payment is posted." />}
          />
        </QueryGate>
      </Card>
    </>
  );
}

/* ───────────────────────────── statement ───────────────────────────── */

type Entry = SupplierStatement["entries"][number];

function StatementView({ supplierId, onBack }: { supplierId: string; onBack: () => void }) {
  const today = useToday();
  const [period, setPeriod] = useState<Period>({ from: "", to: "" });
  const to = period.to || today || "";
  const from = period.from || (to ? `${to.slice(0, 4)}-${to.slice(5, 7)}-01` : "");

  const statement = useQuery<SupplierStatement>(from && to ? `purchasing/suppliers/${supplierId}/statement:${from}:${to}` : null, async () => (await api.get<{ data: SupplierStatement }>(`purchasing/suppliers/${supplierId}/statement`, { date_from: from, date_to: to })).data);
  const s = statement.data;

  const columns: ReportColumn<Entry>[] = [
    { header: "Date", cell: (e) => date(e.date), csv: (e) => e.date },
    { header: "Document", cell: (e) => <span className="font-mono text-[12px]">{e.document_number}</span>, csv: (e) => e.document_number },
    { header: "Type", cell: (e) => label(e.document_type), csv: (e) => label(e.document_type) },
    { header: "Description", cell: (e) => e.description ?? "", csv: (e) => e.description ?? "" },
    { header: "Paid (Dr)", align: "right", cell: (e) => (num(e.debit) ? amount(num(e.debit)) : ""), csv: (e) => e.debit, total: s ? amount(num(s.total_debits)) : "" },
    { header: "Invoiced (Cr)", align: "right", cell: (e) => (num(e.credit) ? amount(num(e.credit)) : ""), csv: (e) => e.credit, total: s ? amount(num(s.total_credits)) : "" },
    { header: "Balance owed", align: "right", cell: (e) => amount(num(e.balance)), csv: (e) => e.balance, total: s ? amount(num(s.closing_balance)) : "" },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Supplier Payables", href: "/purchasing/payables" }, { label: "Statement" }]}
        title={s ? `Statement: ${s.supplier.name}` : "Supplier statement"}
        description="Every invoice, payment and reversal in the period, with a running balance. Positive balances are amounts we owe."
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={onBack}>
              Back
            </Button>
            <ReportActions filename={`supplier-statement-${s?.supplier.code ?? supplierId}-${from}-${to}`} columns={columns} rows={s?.entries ?? []} />
          </>
        }
      />
      <div className="no-print mb-4">
        <PeriodFilter value={{ from, to }} onChange={setPeriod} />
      </div>
      <QueryGate query={statement}>
        {s && (
          <>
            <div className="no-print mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
              <StatCard label="Opening balance" value={moneyShort(num(s.opening_balance))} tone="info" note={`Before ${date(s.date_from)}`} />
              <StatCard label="Closing balance" value={moneyShort(num(s.closing_balance))} tone={num(s.closing_balance) > 0 ? "warning" : "success"} note={`At ${date(s.date_to)}`} />
            </div>
            <Card>
              <div className="px-1 pt-1 print:px-0">
                <p className="hidden px-3 pt-2 text-[12px] print:block">
                  Opening balance {amount(num(s.opening_balance))} · {s.supplier.name} ({s.supplier.code})
                </p>
                <ReportTable title={`Supplier statement – ${s.supplier.name}`} period={{ from: s.date_from, to: s.date_to }} columns={columns} rows={s.entries} rowKey={(e) => `${e.document_number}:${e.date}:${e.debit}:${e.credit}:${e.balance}`} />
              </div>
            </Card>
          </>
        )}
      </QueryGate>
    </>
  );
}
