"use client";

import { ArrowLeft } from "lucide-react";
import { useState } from "react";
import { PeriodFilter, ReportActions, ReportTable, type Period, type ReportColumn } from "@/components/erp/report";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { PageHeader, StatCard } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { api } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { CustomerStatement } from "@/lib/api/types";
import { amount, date, label, moneyShort, num } from "@/lib/format";

type Entry = CustomerStatement["entries"][number];

/** Full transaction report of one customer. Empty dates cover the whole history. */
export function CustomerStatementView({ customerId, onBack }: { customerId: string; onBack: () => void }) {
  const [period, setPeriod] = useState<Period>({ from: "", to: "" });
  const path = `${PATHS.customers}/${customerId}/statement`;
  const statement = useQuery<CustomerStatement>(`${path}:${period.from}:${period.to}`, async () => {
    const params = { ...(period.from && { date_from: period.from }), ...(period.to && { date_to: period.to }) };
    return (await api.get<{ data: CustomerStatement }>(path, params)).data;
  });
  const s = statement.data;

  const columns: ReportColumn<Entry>[] = [
    { header: "Date", cell: (e) => date(e.date), csv: (e) => e.date },
    { header: "Document", cell: (e) => <span className="font-mono text-[12px]">{e.document_number}</span>, csv: (e) => e.document_number },
    { header: "Type", cell: (e) => label(e.document_type), csv: (e) => label(e.document_type) },
    { header: "Description", cell: (e) => e.description ?? "", csv: (e) => e.description ?? "" },
    { header: "Debit", align: "right", cell: (e) => (num(e.debit) ? amount(num(e.debit)) : ""), csv: (e) => e.debit, total: s ? amount(num(s.total_debits)) : "" },
    { header: "Credit", align: "right", cell: (e) => (num(e.credit) ? amount(num(e.credit)) : ""), csv: (e) => e.credit, total: s ? amount(num(s.total_credits)) : "" },
    { header: "Balance due", align: "right", cell: (e) => amount(num(e.balance)), csv: (e) => e.balance, total: s ? amount(num(s.closing_balance)) : "" },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Master Data" }, { label: "Customers", href: "/customers" }, { label: "Report" }]}
        title={s ? `Report: ${s.customer.name}` : "Customer report"}
        description="Every invoice, receipt, return and reversal, with a running balance. Leave the dates empty for the full history."
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={onBack}>
              Back
            </Button>
            <ReportActions filename={`customer-report-${s?.customer.code ?? customerId}`} columns={columns} rows={s?.entries ?? []} />
          </>
        }
      />
      <div className="no-print mb-4">
        <PeriodFilter value={period} onChange={setPeriod} />
      </div>
      <QueryGate query={statement}>
        {s && (
          <>
            <div className="no-print mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
              <StatCard label="Opening balance" value={moneyShort(num(s.opening_balance))} tone="info" note={`Before ${date(s.date_from)}`} />
              <StatCard label="Total debits" value={moneyShort(num(s.total_debits))} note="Invoices and charges" />
              <StatCard label="Total credits" value={moneyShort(num(s.total_credits))} tone="success" note="Receipts and returns" />
              <StatCard label="Balance due" value={moneyShort(num(s.closing_balance))} tone={num(s.closing_balance) > 0 ? "warning" : "success"} note={`At ${date(s.date_to)}`} />
            </div>
            <Card>
              <div className="px-1 pt-1 print:px-0">
                <p className="hidden px-3 pt-2 text-[12px] print:block">
                  {s.customer.name} ({s.customer.code}) · Opening balance {amount(num(s.opening_balance))}
                </p>
                <ReportTable title={`Customer report – ${s.customer.name}`} period={{ from: s.date_from, to: s.date_to }} columns={columns} rows={s.entries} rowKey={(e) => String(e.id)} />
              </div>
            </Card>
          </>
        )}
      </QueryGate>
    </>
  );
}
