"use client";

import { Banknote, Plus, Receipt, RotateCcw, Trash2, Wand2 } from "lucide-react";
import { useEffect, useState } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, Pagination, type Column } from "@/components/ui/data-table";
import { DateInput, Field, FormSection, Input, SearchInput, Select, Textarea } from "@/components/ui/form";
import { Dialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, useBranches, useCustomers, useReps } from "@/lib/api/resources";
import type { CustomerTransactions, SalesInvoice } from "@/lib/api/types";
import { date, dateTime, int, label, money, num, round2 } from "@/lib/format";
import { useHashRoute } from "@/lib/use-hash-route";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

const RECEIPTS = "collections/receipts";

type Ref = { id: string; code: string; name: string };

export interface ReceiptSummary {
  id: string;
  receipt_number: string;
  receipt_date: string;
  customer: Ref;
  sales_representative: Ref | null;
  status: "draft" | "posted" | "reversed";
  origin: string;
  total_amount: string;
  allocated_amount: string;
  /** The part of the receipt that paid the customer's old outstanding (opening) balance. */
  opening_balance_amount?: string;
  unallocated_amount: string;
}

export interface ReceiptDetail extends ReceiptSummary {
  branch: Ref;
  notes: string | null;
  posted_at: string | null;
  reversed_at: string | null;
  reversal_reason: string | null;
  payments: { amount: string; reference: string | null; payment_method: { id: string; name: string } | null; cash_bank_account: Ref | null }[];
  allocations: { sales_invoice_id: string; invoice_number: string; invoice_date: string; amount: string; status: string }[];
}

interface PaymentMethod {
  id: string;
  code: string;
  name: string;
  method_type: string;
  requires_reference: boolean;
  default_cash_bank_account_id: string | null;
}

interface CashBankAccount {
  id: string;
  code: string;
  name: string;
  account_kind: string;
  branch_id: string | null;
  sales_representative: Ref | null;
  is_own_float: boolean;
}

const usePaymentMethods = () =>
  useQuery<PaymentMethod[]>("collections/payment-methods:all", async () => (await api.get<{ data: PaymentMethod[] }>("collections/payment-methods")).data);
const useCashBankAccounts = () =>
  useQuery<CashBankAccount[]>("collections/cash-bank-accounts:all", async () => (await api.get<{ data: CashBankAccount[] }>("collections/cash-bank-accounts")).data);

/** Posted invoices of a customer that still have a balance, oldest first. */
function useOpenInvoices(customerId: string) {
  return useQuery<SalesInvoice[]>(customerId ? `${PATHS.invoices}:open:${customerId}` : null, async () => {
    const [unpaid, partial] = await Promise.all(
      (["unpaid", "partial"] as const).map((payment_status) => fetchAll<SalesInvoice>(PATHS.invoices, { customer_id: customerId, status: "posted", payment_status })),
    );
    return [...unpaid, ...partial].sort((a, b) => a.invoice_date.localeCompare(b.invoice_date) || a.invoice_number.localeCompare(b.invoice_number));
  });
}

interface Filters {
  search: string;
  status: string;
  date_from: string;
  date_to: string;
}
const EMPTY: Filters = { search: "", status: "", date_from: "", date_to: "" };

/** Customer receipts: record money received, allocate it to open invoices, and reverse mistakes. */
export function ReceiptsView() {
  const { can } = useSession();
  const [filters, setFilters] = useState<Filters>(EMPTY);
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  // The open receipt is in the address, so reports can link straight to it.
  const [route, go] = useHashRoute();
  const viewId = route[0] === "view" ? (route[1] ?? null) : null;
  const setViewId = (id: string | null) => go(id ? `view/${id}` : "");
  const [creating, setCreating] = useState(false);

  // Search waits for a pause in typing so every keystroke does not hit the server.
  useEffect(() => {
    const t = setTimeout(() => {
      setFilters((f) => (f.search === search.trim() ? f : { ...f, search: search.trim() }));
      setPage(1);
    }, 350);
    return () => clearTimeout(t);
  }, [search]);

  const set = (key: keyof Filters, value: string) => {
    setFilters((f) => ({ ...f, [key]: value }));
    setPage(1);
  };

  const query = { ...filters, page, per_page: perPage };
  const receipts = useQuery(`${RECEIPTS}:${JSON.stringify(query)}`, async () => {
    const params = Object.fromEntries(Object.entries(query).filter(([, v]) => v !== ""));
    const res = await api.get<{ data: ReceiptSummary[]; meta: { total: number; last_page: number } }>(RECEIPTS, params);
    return { rows: res.data, total: res.meta.total, lastPage: res.meta.last_page };
  });
  const result = receipts.data;

  const columns: Column<ReceiptSummary>[] = [
    { key: "number", header: "Receipt", cell: (r) => <span className="font-mono text-[12px] font-medium text-fg">{r.receipt_number}</span> },
    { key: "date", header: "Date", cell: (r) => <span className="tnum whitespace-nowrap">{date(r.receipt_date)}</span> },
    {
      key: "customer",
      header: "Customer",
      cell: (r) => (
        <div className="min-w-0">
          <div className="truncate text-fg">{r.customer.name}</div>
          <div className="font-mono text-[11px] text-fg-muted">{r.customer.code}</div>
        </div>
      ),
    },
    { key: "rep", header: "Representative", hideBelow: "lg", cell: (r) => r.sales_representative?.name ?? <span className="text-fg-subtle">—</span> },
    { key: "amount", header: "Amount", align: "right", cell: (r) => <span className="tnum font-medium">{money(num(r.total_amount))}</span> },
    {
      key: "unallocated",
      header: "Unallocated",
      align: "right",
      hideBelow: "md",
      cell: (r) =>
        num(r.unallocated_amount) > 0 && r.status === "posted" ? (
          <span className="tnum text-warning">{money(num(r.unallocated_amount))}</span>
        ) : (
          <span className="text-fg-subtle">—</span>
        ),
    },
    {
      key: "status",
      header: "Status",
      cell: (r) => (
        <div className="flex flex-wrap gap-1">
          <StatusBadge status={r.status} />
          {r.origin === "mobile" && <Badge tone="info">Mobile</Badge>}
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Customer Receipts" }]}
        title="Customer Receipts"
        description="Money received from customers, and the invoices it settles. Mistakes are corrected by reversing the receipt."
        actions={
          can("collections.receipts.post") ? (
            <Button variant="primary" icon={Plus} onClick={() => setCreating(true)}>
              New receipt
            </Button>
          ) : undefined
        }
      />
      <Card>
        <Toolbar right={result ? <span className="tnum">{int(result.total)} receipts</span> : undefined}>
          <SearchInput value={search} onChange={setSearch} placeholder="Receipt number or customer…" className="sm:w-72" label="Search receipts" />
          <Select aria-label="Filter by status" value={filters.status} onChange={(e) => set("status", e.target.value)} className="sm:w-36">
            <option value="">Any status</option>
            <option value="posted">Posted</option>
            <option value="reversed">Reversed</option>
          </Select>
          <DateInput aria-label="From date" value={filters.date_from} max={filters.date_to || undefined} onChange={(e) => set("date_from", e.target.value)} className="sm:w-40" />
          <DateInput aria-label="To date" value={filters.date_to} min={filters.date_from || undefined} onChange={(e) => set("date_to", e.target.value)} className="sm:w-40" />
        </Toolbar>
        <QueryGate query={receipts}>
          <DataTable
            rows={result?.rows ?? []}
            columns={columns}
            rowKey={(r) => r.id}
            onRowClick={(r) => setViewId(r.id)}
            paginate={false}
            caption="Customer receipts"
            empty={<EmptyState icon={Receipt} title="No receipts match" description="Try a wider date range or clear the filters." />}
          />
          {result && result.total > 0 && (
            <Pagination
              page={page}
              pages={Math.max(1, result.lastPage)}
              total={result.total}
              pageSize={perPage}
              onPage={setPage}
              onPageSize={(n) => {
                setPerPage(n);
                setPage(1);
              }}
            />
          )}
        </QueryGate>
      </Card>

      <ReceiptDrawer id={viewId} onClose={() => setViewId(null)} />
      {creating && <ReceiptFormDialog onClose={() => setCreating(false)} onCreated={(id) => setViewId(id)} />}
    </>
  );
}

function ReceiptDrawer({ id, onClose }: { id: string | null; onClose: () => void }) {
  const { can } = useSession();
  const receipt = useQuery<ReceiptDetail>(id ? `${RECEIPTS}/${id}` : null, async () => (await api.get<{ data: ReceiptDetail }>(`${RECEIPTS}/${id}`)).data);
  const [reversing, setReversing] = useState(false);
  const r = receipt.data && receipt.data.id === id ? receipt.data : undefined;

  return (
    <>
      <Drawer
        open={!!id}
        onClose={onClose}
        title={r?.receipt_number ?? "Receipt"}
        subtitle={r ? `${r.customer.name} · ${date(r.receipt_date)}` : undefined}
        badges={r ? <StatusBadge status={r.status} /> : undefined}
        footer={
          r && r.status === "posted" && can("collections.receipts.reverse") ? (
            <Button variant="danger" icon={RotateCcw} onClick={() => setReversing(true)}>
              Reverse receipt
            </Button>
          ) : undefined
        }
      >
        <QueryGate query={receipt} rows={6}>
          {r && (
            <div className="space-y-6">
              {r.status === "reversed" && (
                <Notice tone="warning" title="Reversed">
                  {r.reversed_at ? `${dateTime(r.reversed_at)}. ` : ""}
                  {r.reversal_reason}
                </Notice>
              )}
              <DetailList
                items={[
                  ["Customer", `${r.customer.name} (${r.customer.code})`],
                  ["Amount", money(num(r.total_amount))],
                  ["Allocated", money(num(r.allocated_amount))],
                  ...(num(r.opening_balance_amount ?? "0") > 0 ? ([["Paid towards old balance", money(num(r.opening_balance_amount ?? "0"))]] as [string, string][]) : []),
                  ["Unallocated", money(num(r.unallocated_amount))],
                  ["Representative", r.sales_representative ? `${r.sales_representative.name} (${r.sales_representative.code})` : "—"],
                  ["Branch", r.branch.name],
                  ["Recorded from", label(r.origin)],
                  ["Posted", r.posted_at ? dateTime(r.posted_at) : "—"],
                  ["Notes", r.notes ?? "—"],
                ]}
              />
              <div>
                <h3 className="eyebrow mb-2">Payments</h3>
                <ul className="divide-y divide-border rounded-lg border border-border text-[13px]">
                  {r.payments.map((p, i) => (
                    <li key={i} className="flex items-start justify-between gap-3 px-3 py-2">
                      <span className="min-w-0">
                        <span className="block text-fg">{p.payment_method?.name ?? "—"}</span>
                        <span className="block text-[12px] text-fg-muted">{[p.cash_bank_account?.name, p.reference].filter(Boolean).join(" · ")}</span>
                      </span>
                      <span className="tnum shrink-0 font-medium">{money(num(p.amount))}</span>
                    </li>
                  ))}
                </ul>
              </div>
              <div>
                <h3 className="eyebrow mb-2">Settled invoices</h3>
                {r.allocations.length === 0 ? (
                  <p className="text-[13px] text-fg-muted">Not allocated to any invoice. The amount stays as a credit on the customer&apos;s account.</p>
                ) : (
                  <ul className="divide-y divide-border rounded-lg border border-border text-[13px]">
                    {r.allocations.map((a, i) => (
                      <li key={`${a.sales_invoice_id}-${i}`} className="flex items-center justify-between gap-3 px-3 py-2">
                        <span className="min-w-0">
                          <span className="font-mono text-[12px] text-fg">{a.invoice_number}</span>
                          <span className="ml-2 text-[12px] text-fg-muted">{date(a.invoice_date)}</span>
                          {a.status !== "active" && (
                            <Badge tone="neutral" className="ml-2">
                              {label(a.status)}
                            </Badge>
                          )}
                        </span>
                        <span className="tnum shrink-0">{money(num(a.amount))}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </div>
          )}
        </QueryGate>
      </Drawer>
      {reversing && r && <ReverseDialog receipt={r} onClose={() => setReversing(false)} />}
    </>
  );
}

function ReverseDialog({ receipt, onClose }: { receipt: ReceiptDetail; onClose: () => void }) {
  const toast = useToast();
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    if (!reason.trim()) {
      setError("Say why the receipt is reversed, for example: entered twice, or cheque returned.");
      return;
    }
    setBusy(true);
    try {
      await api.post(`${RECEIPTS}/${receipt.id}/reverse`, { reason: reason.trim() });
      invalidate(RECEIPTS);
      invalidate(PATHS.invoices);
      invalidate(PATHS.reports);
      toast.success("Receipt reversed", `${receipt.receipt_number}: the invoices it settled are open again.`);
      onClose();
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="sm"
      title="Reverse receipt"
      description={`${receipt.receipt_number} · ${money(num(receipt.total_amount))}`}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="danger" icon={RotateCcw} loading={busy} onClick={() => void submit()}>
            Reverse
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <p className="text-[13px] text-fg-muted">
          The receipt and its journal are reversed, and the invoices it settled get their balances back. This cannot be undone; record a new receipt if needed.
        </p>
        <Field label="Reason" required error={error ?? undefined}>
          {(p) => <Textarea {...p} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />}
        </Field>
      </div>
    </Dialog>
  );
}

interface PaymentLine {
  key: number;
  method: string;
  account: string;
  amount: string;
  reference: string;
  /** Cheque tenders only. */
  chequeDate: string;
  bankId: string;
}

const blankLine = (key: number): PaymentLine => ({ key, method: "", account: "", amount: "", reference: "", chequeDate: "", bankId: "" });

/** With `invoice`, the dialog records a full or partial payment of that one invoice. */
export function ReceiptFormDialog({ invoice, onClose, onCreated }: { invoice?: SalesInvoice; onClose: () => void; onCreated?: (id: string) => void }) {
  const toast = useToast();
  const today = useToday();
  const { can, user } = useSession();
  const customers = useCustomers();
  const branches = useBranches();
  const reps = useReps();
  const banks = useQuery<{ id: number; code: string; name: string }[]>(can("accounting.cheques.view") ? "accounting/banks" : null, async () => (await api.get<{ data: { id: number; code: string; name: string }[] }>("accounting/banks")).data);
  const methods = usePaymentMethods();
  const accounts = useCashBankAccounts();
  const officeUser = can("collections.receipts.view_all");

  const [customerId, setCustomerId] = useState(invoice?.customer?.id ?? "");
  const [branchId, setBranchId] = useState(invoice?.branch?.id ?? "");
  const [repId, setRepId] = useState("");
  const [receiptDate, setReceiptDate] = useState("");
  const [notes, setNotes] = useState("");
  const [lines, setLines] = useState<PaymentLine[]>([{ ...blankLine(1), amount: invoice ? num(invoice.balance_due).toFixed(2) : "" }]);
  const [allocations, setAllocations] = useState<Record<string, string>>({});
  const [openingPay, setOpeningPay] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  // One key per dialog: a double click or a retry after a timeout cannot record the receipt twice.
  const [idempotencyKey] = useState(() => crypto.randomUUID());

  const open = useOpenInvoices(invoice ? "" : customerId);
  const customer = (customers.data ?? []).find((c) => c.id === customerId);
  // The old outstanding balance brought from the previous system; a receipt can pay it down to zero.
  const transactions = useQuery<CustomerTransactions>(customerId && !invoice ? `${PATHS.customers}:${customerId}:transactions` : null, async () =>
    (await api.get<{ data: CustomerTransactions }>(`${PATHS.customers}/${customerId}/transactions`)).data,
  );
  const openingOutstanding = round2(num(transactions.data?.opening_balance?.outstanding ?? "0"));
  const total = round2(lines.reduce((s, l) => s + (num(l.amount) || 0), 0));
  // A payment opened from an invoice goes to that invoice only.
  const plan: Record<string, string> = invoice ? (total > 0 ? { [invoice.id]: total.toFixed(2) } : {}) : allocations;
  const openingPaying = invoice ? 0 : round2(num(openingPay) || 0);
  const allocated = round2(Object.values(plan).reduce((s, a) => s + (num(a) || 0), 0) + openingPaying);
  const dateValue = receiptDate || today || "";
  const effectiveBranch = branchId || user?.default_branch?.id || branches.data?.find((b) => b.is_head_office)?.id || "";

  const chooseCustomer = (id: string) => {
    setCustomerId(id);
    setAllocations({});
    setOpeningPay("");
    const c = (customers.data ?? []).find((x) => x.id === id);
    if (c?.branch?.id) setBranchId(c.branch.id);
    if (officeUser && c?.sales_representative?.id) setRepId(c.sales_representative.id);
  };

  // Accounts of the receipt's branch first.
  const accountOptions = [...(accounts.data ?? [])].sort(
    (a, b) => Number(b.branch_id === effectiveBranch) - Number(a.branch_id === effectiveBranch) || a.code.localeCompare(b.code),
  );

  // BD-12: a representative puts cash and cheques only into their own float, transfers and cards only into a bank.
  const allowedAccounts = (methodId: string) => {
    if (officeUser) return accountOptions;
    const type = methods.data?.find((m) => m.id === methodId)?.method_type;
    return accountOptions.filter((a) => (type === "cash" || type === "cheque" ? a.is_own_float : a.account_kind === "bank"));
  };

  const setLine = (key: number, patch: Partial<PaymentLine>) =>
    setLines((ls) =>
      ls.map((l) => {
        if (l.key !== key) return l;
        const next = { ...l, ...patch };
        if (patch.method !== undefined) {
          // Keep the chosen account if the new method still allows it; otherwise suggest one.
          const allowed = allowedAccounts(patch.method);
          if (!allowed.some((a) => a.id === next.account)) {
            const preferred = methods.data?.find((m) => m.id === patch.method)?.default_cash_bank_account_id;
            next.account = allowed.find((a) => a.id === preferred)?.id ?? (officeUser ? "" : allowed[0]?.id ?? "");
          }
        }
        return next;
      }),
    );

  const allocateOldestFirst = () => {
    let left = total;
    const next: Record<string, string> = {};
    for (const inv of open.data ?? []) {
      if (left <= 0) break;
      const take = round2(Math.min(left, num(inv.balance_due)));
      if (take > 0) next[inv.id] = take.toFixed(2);
      left = round2(left - take);
    }
    setAllocations(next);
  };

  const save = async () => {
    const e: Record<string, string> = {};
    if (!customerId) e.customer_id = "Choose the customer who paid.";
    if (!effectiveBranch) e.branch_id = "Choose the branch.";
    lines.forEach((l, i) => {
      const method = methods.data?.find((m) => m.id === l.method);
      if (!l.method) e[`payments.${i}.payment_method_id`] = "Choose how they paid.";
      if (!l.account) e[`payments.${i}.cash_bank_account_id`] = "Choose the account the money went into.";
      if (!(num(l.amount) > 0)) e[`payments.${i}.amount`] = "Enter an amount above zero.";
      if (method?.requires_reference && !l.reference.trim()) e[`payments.${i}.reference`] = `Enter the ${method.name.toLowerCase()} reference.`;
    });
    if (openingPaying > openingOutstanding) e.opening_balance_amount = `The old balance still open is ${money(openingOutstanding)}.`;
    if (allocated > total) e.allocations = `Allocations (${money(allocated)}) are more than the receipt total (${money(total)}).`;
    if (invoice && total > num(invoice.balance_due)) e.allocations = `The payment is more than the balance due (${money(num(invoice.balance_due))}).`;
    for (const inv of open.data ?? []) {
      if (num(allocations[inv.id] ?? "0") > num(inv.balance_due)) e.allocations = `The amount for ${inv.invoice_number} is more than its balance due.`;
    }
    setErrors(e);
    if (Object.keys(e).length) return;

    setBusy(true);
    try {
      const body = {
        branch_id: effectiveBranch,
        customer_id: customerId,
        receipt_date: dateValue,
        ...(officeUser && repId ? { sales_representative_id: repId } : {}),
        notes: notes.trim() || null,
        payments: lines.map((l) => ({
          payment_method_id: l.method,
          cash_bank_account_id: l.account,
          amount: num(l.amount).toFixed(2),
          reference: l.reference.trim() || null,
          ...(methods.data?.find((m) => m.id === l.method)?.method_type === "cheque"
            ? { cheque_date: l.chequeDate || undefined, bank_id: l.bankId ? Number(l.bankId) : undefined }
            : {}),
        })),
        // With nothing picked, the money settles the oldest open invoices; whatever is left stays as a credit.
        ...(Object.keys(plan).length === 0 && openingPaying <= 0 && !invoice ? { auto_allocate: true } : {}),
        ...(openingPaying > 0 ? { opening_balance_amount: openingPaying.toFixed(2) } : {}),
        allocations: Object.entries(plan)
          .filter(([, a]) => num(a) > 0)
          .map(([sales_invoice_id, amount]) => ({ sales_invoice_id, amount: num(amount).toFixed(2) })),
      };
      const res = await api.post<{ data: ReceiptDetail }>(RECEIPTS, body, idempotencyKey);
      invalidate(RECEIPTS);
      invalidate(PATHS.invoices);
      invalidate(PATHS.reports);
      invalidate(PATHS.customers);
      toast.success("Receipt recorded", `${res.data.receipt_number}: ${money(num(res.data.total_amount))} from ${res.data.customer.name}.`);
      onCreated?.(res.data.id);
      onClose();
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Receipt not recorded", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="xl"
      title={invoice ? `Record payment · ${invoice.invoice_number}` : "New receipt"}
      description={
        invoice
          ? `Balance due ${money(num(invoice.balance_due))}. Enter the full amount or a part of it.`
          : "The receipt is posted at once. Allocate it to the old balance and the invoices it pays; anything left stays as a credit on the customer's account."
      }
      footer={
        <>
          <span className="mr-auto text-[13px] text-fg-muted tnum">
            Total {money(total)} · allocated {money(allocated)}
          </span>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" icon={Banknote} loading={busy} onClick={() => void save()}>
            Post receipt
          </Button>
        </>
      }
    >
      <QueryGate query={methods}>
        <div className="space-y-6">
          <FormSection title="Receipt" icon={Receipt}>
            <Field label="Customer" required error={errors.customer_id} span={2}>
              {(p) => (
                <Select {...p} value={customerId} disabled={!!invoice} onChange={(e) => chooseCustomer(e.target.value)}>
                  <option value="">Choose a customer…</option>
                  {(customers.data ?? []).map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name} ({c.code})
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            <Field label="Receipt date" required error={errors.receipt_date}>
              {(p) => <DateInput {...p} value={dateValue} max={today ?? undefined} onChange={(e) => setReceiptDate(e.target.value)} />}
            </Field>
            <Field label="Branch" required error={errors.branch_id}>
              {(p) => (
                <Select {...p} value={effectiveBranch} onChange={(e) => setBranchId(e.target.value)}>
                  <option value="">Choose a branch…</option>
                  {(branches.data ?? []).map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            {officeUser && (
              <Field label="Collected by" error={errors.sales_representative_id} hint="The representative who collected the money, if any.">
                {(p) => (
                  <Select {...p} value={repId} onChange={(e) => setRepId(e.target.value)}>
                    <option value="">Office (no representative)</option>
                    {(reps.data ?? [])
                      .filter((r) => r.status === "active" || r.id === repId)
                      .map((r) => (
                        <option key={r.id} value={r.id}>
                          {r.name} ({r.code})
                        </option>
                      ))}
                  </Select>
                )}
              </Field>
            )}
            <Field label="Notes" error={errors.notes} span={officeUser ? undefined : 2}>
              {(p) => <Input {...p} value={notes} maxLength={1000} onChange={(e) => setNotes(e.target.value)} />}
            </Field>
          </FormSection>

          <FormSection title="Payments" icon={Banknote} columns={1} description="Split a receipt across several tenders, e.g. part cash and part cheque.">
            <div className="space-y-3">
              {lines.map((l, i) => {
                const method = methods.data?.find((m) => m.id === l.method);
                return (
                  <div key={l.key} className="grid grid-cols-1 gap-3 rounded-lg border border-border p-3 sm:grid-cols-[1fr_1.4fr_0.9fr_1fr_auto]">
                    <Field label="Method" required error={errors[`payments.${i}.payment_method_id`]}>
                      {(p) => (
                        <Select {...p} value={l.method} onChange={(e) => setLine(l.key, { method: e.target.value })}>
                          <option value="">Choose…</option>
                          {(methods.data ?? []).map((m) => (
                            <option key={m.id} value={m.id}>
                              {m.name}
                            </option>
                          ))}
                        </Select>
                      )}
                    </Field>
                    <Field label="Paid into" required error={errors[`payments.${i}.cash_bank_account_id`]}>
                      {(p) => (
                        <Select {...p} value={l.account} onChange={(e) => setLine(l.key, { account: e.target.value })}>
                          <option value="">Choose an account…</option>
                          {allowedAccounts(l.method).map((a) => (
                            <option key={a.id} value={a.id}>
                              {a.name} ({a.code})
                            </option>
                          ))}
                        </Select>
                      )}
                    </Field>
                    <Field label="Amount" required error={errors[`payments.${i}.amount`]}>
                      {(p) => <Input {...p} inputMode="decimal" value={l.amount} className="tnum text-right" onChange={(e) => setLine(l.key, { amount: e.target.value })} />}
                    </Field>
                    <Field
                      label="Reference"
                      required={method?.requires_reference}
                      error={errors[`payments.${i}.reference`]}
                      hint={method?.method_type === "cheque" ? "Cheque number only (max 30 characters)" : undefined}
                    >
                      {(p) => <Input {...p} value={l.reference} maxLength={method?.method_type === "cheque" ? 30 : 100} onChange={(e) => setLine(l.key, { reference: e.target.value })} />}
                    </Field>
                    <div className="flex items-end">
                      <Button
                        variant="ghost"
                        icon={Trash2}
                        aria-label="Remove payment"
                        disabled={lines.length === 1}
                        onClick={() => setLines((ls) => ls.filter((x) => x.key !== l.key))}
                      />
                    </div>
                    {method?.method_type === "cheque" && (
                      <div className="grid grid-cols-1 gap-3 sm:col-span-full sm:grid-cols-2">
                        <Field label="Cheque date" hint="Leave empty if dated today. A later date makes it post-dated.">
                          {(p) => <DateInput {...p} value={l.chequeDate} onChange={(e) => setLine(l.key, { chequeDate: e.target.value })} />}
                        </Field>
                        {banks.data && banks.data.length > 0 && (
                          <Field label="Drawer's bank">
                            {(p) => (
                              <Select {...p} value={l.bankId} onChange={(e) => setLine(l.key, { bankId: e.target.value })}>
                                <option value="">Not recorded</option>
                                {banks.data?.map((b) => (
                                  <option key={b.id} value={b.id}>
                                    {b.name}
                                  </option>
                                ))}
                              </Select>
                            )}
                          </Field>
                        )}
                      </div>
                    )}
                  </div>
                );
              })}
              <Button size="sm" icon={Plus} onClick={() => setLines((ls) => [...ls, blankLine(Math.max(...ls.map((x) => x.key)) + 1)])}>
                Add payment
              </Button>
            </div>
          </FormSection>

          {!invoice && openingOutstanding > 0 && (
            <FormSection title="Old outstanding balance" icon={Receipt} columns={1}>
              <div className="space-y-3">
                <p className="tnum text-[13px] text-fg-muted">
                  {customer?.name ?? "This customer"} still owes {money(openingOutstanding)} from before the system started
                  {num(transactions.data?.opening_balance?.paid ?? "0") > 0 ? ` (${money(num(transactions.data?.opening_balance?.paid ?? "0"))} of ${money(num(transactions.data?.opening_balance?.amount ?? "0"))} already paid)` : ""}. Enter how much of this receipt pays it.
                </p>
                <div className="flex flex-wrap items-end gap-2">
                  <Field label="Pay towards old balance" error={errors.opening_balance_amount} className="w-48">
                    {(p) => <Input {...p} inputMode="decimal" value={openingPay} className="tnum text-right" onChange={(e) => setOpeningPay(e.target.value)} />}
                  </Field>
                  <Button size="sm" icon={Wand2} disabled={total <= 0} onClick={() => setOpeningPay(Math.min(total, openingOutstanding).toFixed(2))}>
                    Pay as much as possible
                  </Button>
                </div>
              </div>
            </FormSection>
          )}

          <FormSection title="Invoices settled" icon={Receipt} columns={1}>
            {invoice ? (
              <div className="space-y-2">
                <p className="tnum text-[13px] text-fg-muted">
                  {invoice.invoice_number}: paying {money(total)} of {money(num(invoice.balance_due))}, {money(Math.max(0, round2(num(invoice.balance_due) - total)))} left.
                </p>
                {errors.allocations && (
                  <p className="text-[12px] text-danger" role="alert">
                    {errors.allocations}
                  </p>
                )}
              </div>
            ) : !customerId ? (
              <p className="text-[13px] text-fg-muted">Choose a customer to see their open invoices.</p>
            ) : (
              <QueryGate query={open} rows={3}>
                {(open.data ?? []).length === 0 ? (
                  <Notice tone="info">{customer?.name ?? "This customer"} has no open invoices. The receipt is kept as a credit on their account.</Notice>
                ) : (
                  <div className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <p className="text-[13px] text-fg-muted">Enter how much of the receipt pays each invoice. If you leave this and the old balance empty, the old balance and then the oldest invoices are paid first.</p>
                      <Button size="sm" icon={Wand2} disabled={total <= 0} onClick={allocateOldestFirst}>
                        Oldest first
                      </Button>
                    </div>
                    {errors.allocations && (
                      <p className="text-[12px] text-danger" role="alert">
                        {errors.allocations}
                      </p>
                    )}
                    <div className="overflow-x-auto rounded-lg border border-border">
                      <table className="w-full text-[13px]">
                        <thead>
                          <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] uppercase tracking-wider text-fg-subtle">
                            <th scope="col" className="px-3 py-2">
                              Invoice
                            </th>
                            <th scope="col" className="px-3 py-2">
                              Date
                            </th>
                            <th scope="col" className="hidden px-3 py-2 sm:table-cell">
                              Due
                            </th>
                            <th scope="col" className="px-3 py-2 text-right">
                              Balance
                            </th>
                            <th scope="col" className="w-36 px-3 py-2 text-right">
                              Allocate
                            </th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-border">
                          {(open.data ?? []).map((inv) => (
                            <tr key={inv.id}>
                              <td className="px-3 py-2 font-mono text-[12px]">{inv.invoice_number}</td>
                              <td className="tnum px-3 py-2">{date(inv.invoice_date)}</td>
                              <td className="tnum hidden px-3 py-2 sm:table-cell">{date(inv.due_date)}</td>
                              <td className="tnum px-3 py-2 text-right">{money(num(inv.balance_due))}</td>
                              <td className="px-3 py-1.5">
                                <Input
                                  aria-label={`Allocate to ${inv.invoice_number}`}
                                  inputMode="decimal"
                                  value={allocations[inv.id] ?? ""}
                                  className="tnum text-right"
                                  onChange={(e) => setAllocations((a) => ({ ...a, [inv.id]: e.target.value }))}
                                />
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </div>
                )}
              </QueryGate>
            )}
          </FormSection>
        </div>
      </QueryGate>
    </Dialog>
  );
}
