"use client";

import { Plus, RotateCcw } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput } from "@/components/ui/form";
import { PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { SalesReturn } from "@/lib/api/types";
import { amount, date, moneyShort, num } from "@/lib/format";
import { UnlinkedReturnDialog } from "./unlinked-return-dialog";

/** Posted customer returns from the web ERP and the mobile app. Returns start from a posted invoice, or without one for older sales. */
export function ReturnsView() {
  const [q, setQ] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [creating, setCreating] = useState(false);
  const filters = { date_from: from || undefined, date_to: to || undefined };
  const returns = useQuery<SalesReturn[]>(`${PATHS.salesReturns}:list:${JSON.stringify(filters)}`, () => fetchAll<SalesReturn>(PATHS.salesReturns, filters, 100, 10));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (returns.data ?? []).filter((r) => !t || [r.return_number, r.invoice?.invoice_number ?? "", r.customer?.name ?? "", r.customer?.code ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [returns.data, q]);
  const total = rows.reduce((a, r) => a + num(r.grand_total), 0);

  const columns: Column<SalesReturn>[] = [
    { key: "number", header: "Return no.", sortValue: (r) => r.return_number, cell: (r) => <span className="font-mono text-[12px] font-medium">{r.return_number}</span> },
    {
      key: "invoice",
      header: "Invoice",
      sortValue: (r) => r.invoice?.invoice_number ?? "",
      cell: (r) =>
        r.invoice ? (
          <Link href={`/sales/invoices#view/${r.invoice.id}`} className="font-mono text-[12px] text-accent hover:underline">
            {r.invoice.invoice_number}
          </Link>
        ) : (
          <span className="text-fg-subtle">—</span>
        ),
    },
    { key: "customer", header: "Customer", sortValue: (r) => r.customer?.name ?? "", cell: (r) => r.customer?.name },
    { key: "date", header: "Date", sortValue: (r) => r.return_date + r.return_number, cell: (r) => <span className="tnum">{date(r.return_date)}</span> },
    { key: "rep", header: "Sales rep", sortValue: (r) => r.sales_representative?.name ?? "", cell: (r) => r.sales_representative?.name ?? <span className="text-fg-subtle">—</span>, hideBelow: "lg" },
    { key: "origin", header: "From", sortValue: (r) => r.origin, cell: (r) => <StatusBadge status={r.origin} />, hideBelow: "md" },
    { key: "total", header: "Credit (LKR)", align: "right", sortValue: (r) => num(r.grand_total), cell: (r) => <span className="font-medium">{amount(num(r.grand_total))}</span> },
    { key: "status", header: "Status", sortValue: (r) => r.status, cell: (r) => <StatusBadge status={r.status} /> },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Sales" }, { label: "Sales Returns" }]}
        title="Sales Returns"
        description="Goods customers gave back. To record one, open a posted invoice and choose Return goods. For sales made before this system, use Return without invoice."
        actions={
          <Button variant="primary" icon={Plus} onClick={() => setCreating(true)}>
            Return without invoice
          </Button>
        }
      />
      <Card>
        <Toolbar right={<span className="tnum">{rows.length} returns · {moneyShort(total)}</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Return, invoice, customer…" className="sm:w-60" label="Search returns" />
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
        </Toolbar>
        <QueryGate query={returns}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.id}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Sales returns"
            empty={<EmptyState icon={RotateCcw} title="No returns yet" description="Returns appear here once recorded from an invoice or the mobile app." />}
          />
        </QueryGate>
      </Card>
      {creating && <UnlinkedReturnDialog onClose={() => setCreating(false)} />}
    </>
  );
}
