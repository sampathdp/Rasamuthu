"use client";

import { ArrowDownLeft, ArrowUpRight, Landmark, Wallet } from "lucide-react";
import { useState } from "react";
import { KpiCard, KpiGrid, ReportToolbar } from "@/components/erp/report-kit";
import { PeriodFilter, ReportActions, ReportTable, type Period, type ReportColumn } from "@/components/erp/report";
import { Card } from "@/components/ui/card";
import { DateInput, Select } from "@/components/ui/form";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { PageSkeleton } from "@/components/ui/states";
import { api, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import type { CashBankBook, DailyCashSummary } from "@/lib/api/types";
import { amount, date, num } from "@/lib/format";
import { useToday } from "@/lib/use-today";

const SOURCE_LABEL: Record<string, string> = {
  customer_receipt: "Receipt",
  supplier_payment: "Supplier payment",
  bank_transaction: "Bank charge / interest",
  bank_deposit: "Bank deposit",
  cheque: "Cheque",
  manual: "Journal",
  reversal: "Reversal",
  sales_invoice: "Sales invoice",
};
const sourceLabel = (s: string) => SOURCE_LABEL[s] ?? s.replace(/_/g, " ");

interface AccountOption {
  id: string;
  code: string;
  name: string;
  account_kind: "cash" | "bank";
  is_active: boolean;
}

type Line = CashBankBook["lines"][number];

/** Cash book (cash and float accounts) or bank book (bank accounts): receipts, payments, running balance. */
export function CashBookView({ kind }: { kind: "cash" | "bank" }) {
  const today = useToday();
  const [picked, setPicked] = useState<Period | null>(null);
  const [chosen, setChosen] = useState("");
  const period = picked ?? (today ? { from: `${today.slice(0, 8)}01`, to: today } : null);
  const complete = !!period?.from && !!period.to && period.from <= period.to;
  const name = kind === "bank" ? "Bank Book" : "Cash Book";

  const accounts = useQuery<AccountOption[]>(`accounting/cash-bank-accounts:${kind}-book`, async () => {
    const all = await fetchAll<AccountOption>("accounting/cash-bank-accounts", undefined, 100, 5);
    return all.filter((a) => a.is_active && (kind === "bank" ? a.account_kind === "bank" : a.account_kind === "cash"));
  });
  const list = accounts.data ?? [];
  const accountId = chosen || list[0]?.id || "";

  const book = useQuery<CashBankBook>(complete && accountId ? `accounting/reports:cash-book:${accountId}:${period.from}:${period.to}` : null, async () => {
    const res = await api.get<{ data: CashBankBook }>("accounting/reports/cash-book", { cash_bank_account_id: accountId, date_from: period!.from, date_to: period!.to, per_page: 500 });
    return res.data;
  });

  if (!period) return <PageSkeleton />;
  const data = book.data;
  const rows = data?.lines ?? [];
  const money = (v: string) => (num(v) ? amount(num(v)) : "");
  const columns: ReportColumn<Line>[] = [
    { header: "Date", cell: (l) => date(l.entry_date), csv: (l) => l.entry_date, total: "Totals" },
    { header: "Entry", cell: (l) => <span className="font-mono text-[12px]">{l.entry_number}</span>, csv: (l) => l.entry_number },
    { header: "Particulars", cell: (l) => `${l.description ?? l.reference ?? "—"} (${sourceLabel(l.source)})`, csv: (l) => `${l.description ?? l.reference ?? ""} (${sourceLabel(l.source)})` },
    { header: "Receipts", align: "right", cell: (l) => money(l.receipt), csv: (l) => l.receipt, total: data ? amount(num(data.total_receipts)) : "" },
    { header: "Payments", align: "right", cell: (l) => money(l.payment), csv: (l) => l.payment, total: data ? amount(num(data.total_payments)) : "" },
    { header: "Balance", align: "right", cell: (l) => amount(num(l.running_balance)), csv: (l) => l.running_balance, total: data ? amount(num(data.closing_balance)) : "" },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: name }]}
        title={name}
        description={kind === "bank" ? "Money in and out of a bank account, from the ledger, with a running balance." : "Money in and out of a cash or float account, from the ledger, with a running balance."}
        actions={<ReportActions filename={`${kind}-book-${period.from}-${period.to}`} columns={columns} rows={rows} />}
      />
      {data && (
        <KpiGrid columns={4}>
          <KpiCard label="Opening balance" value={amount(num(data.opening_balance))} icon={Landmark} tone="info" />
          <KpiCard label="Receipts" value={amount(num(data.total_receipts))} icon={ArrowDownLeft} tone="success" />
          <KpiCard label="Payments" value={amount(num(data.total_payments))} icon={ArrowUpRight} tone="warning" />
          <KpiCard label="Closing balance" value={amount(num(data.closing_balance))} icon={Wallet} tone="accent" />
        </KpiGrid>
      )}
      <Card className="overflow-hidden">
        <div className="no-print">
          <ReportToolbar right={<span className="tnum">{data?.pagination.total ?? 0} lines</span>}>
            <Select aria-label={kind === "bank" ? "Bank account" : "Cash account"} value={accountId} onChange={(e) => setChosen(e.target.value)} className="sm:w-64">
              {list.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.name} ({a.code})
                </option>
              ))}
            </Select>
            <PeriodFilter value={period} onChange={setPicked} />
          </ReportToolbar>
        </div>
        {!complete ? (
          <p className="p-4 text-[13px] text-fg-muted">Choose a from date that is not after the to date.</p>
        ) : list.length === 0 && !accounts.loading ? (
          <p className="p-4 text-[13px] text-fg-muted">No active {kind} accounts. Add one under Cash &amp; Bank Accounts.</p>
        ) : (
          <QueryGate query={book}>
            {data && (
              <>
                <p className="px-4 pt-3 text-[13px] text-fg-muted print:hidden">Balance brought forward: LKR {amount(num(data.opening_balance))}</p>
                <ReportTable title={`${name}: ${data.cash_bank_account.name}`} period={period} columns={columns} rows={rows} rowKey={(l) => `${l.entry_number}:${l.running_balance}:${l.receipt}:${l.payment}`} />
                {data.pagination.total > rows.length && <p className="px-4 pb-3 text-[13px] text-warning">Showing the first {rows.length} of {data.pagination.total} lines. Narrow the period to see the rest.</p>}
              </>
            )}
          </QueryGate>
        )}
      </Card>
    </>
  );
}

type Account = DailyCashSummary["accounts"][number];

export function DailyCashSummaryView() {
  const today = useToday();
  const [picked, setPicked] = useState<string | null>(null);
  const day = picked ?? today;

  const summary = useQuery<DailyCashSummary>(day ? `accounting/reports:daily-cash:${day}` : null, async () => (await api.get<{ data: DailyCashSummary }>("accounting/reports/daily-cash-summary", { date: day! })).data);

  if (!day) return <PageSkeleton />;
  const data = summary.data;
  const rows = data?.accounts ?? [];
  const period = { from: day, to: day };
  const columns: ReportColumn<Account>[] = [
    { header: "Account", cell: (a) => `${a.cash_bank_account.name} (${a.cash_bank_account.code})`, csv: (a) => a.cash_bank_account.name, total: "Total" },
    { header: "Type", cell: (a) => (a.cash_bank_account.account_kind === "bank" ? "Bank" : "Cash"), csv: (a) => a.cash_bank_account.account_kind },
    { header: "Opening", align: "right", cell: (a) => amount(num(a.opening_balance)), csv: (a) => a.opening_balance, total: data ? amount(num(data.totals.opening_balance)) : "" },
    { header: "Receipts", align: "right", cell: (a) => amount(num(a.receipts)), csv: (a) => a.receipts, total: data ? amount(num(data.totals.receipts)) : "" },
    { header: "Payments", align: "right", cell: (a) => amount(num(a.payments)), csv: (a) => a.payments, total: data ? amount(num(data.totals.payments)) : "" },
    { header: "Closing", align: "right", cell: (a) => amount(num(a.closing_balance)), csv: (a) => a.closing_balance, total: data ? amount(num(data.totals.closing_balance)) : "" },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Daily Cash Summary" }]}
        title="Daily Cash Summary"
        description="Opening, receipts, payments and closing of every cash, float and bank account for one day."
        actions={<ReportActions filename={`daily-cash-summary-${day}`} columns={columns} rows={rows} />}
      />
      <Card className="overflow-hidden">
        <div className="no-print">
          <ReportToolbar>
            <DateInput aria-label="Date" value={day} max={today ?? undefined} onChange={(e) => e.target.value && setPicked(e.target.value)} className="sm:w-40" />
          </ReportToolbar>
        </div>
        <QueryGate query={summary}>
          <ReportTable title="Daily cash summary" period={period} columns={columns} rows={rows} rowKey={(a) => a.cash_bank_account.id} />
          {rows.some((a) => a.by_source.length > 0) && (
            <div className="border-t border-border p-4">
              <h3 className="mb-2 text-[13px] font-semibold">What moved today</h3>
              <ul className="space-y-1 text-[13px]">
                {rows.filter((a) => a.by_source.length > 0).map((a) => (
                  <li key={a.cash_bank_account.id}>
                    <span className="font-medium">{a.cash_bank_account.name}</span>
                    <span className="text-fg-muted">
                      {" — "}
                      {a.by_source.map((s) => `${sourceLabel(s.source)}: ${num(s.receipts) ? `in ${amount(num(s.receipts))}` : ""}${num(s.receipts) && num(s.payments) ? ", " : ""}${num(s.payments) ? `out ${amount(num(s.payments))}` : ""}`).join("; ")}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </QueryGate>
      </Card>
    </>
  );
}
