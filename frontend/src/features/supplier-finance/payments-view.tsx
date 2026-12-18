"use client";

import { ArrowLeft, Eye, HandCoins, Info, Plus, Printer, Save, Undo2, Wallet } from "lucide-react";
import { useMemo, useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { SupplierPicker } from "@/components/erp/supplier-picker";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, Field, Input, NumberInput, SearchInput, Select, Textarea } from "@/components/ui/form";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useSuppliers } from "@/lib/api/resources";
import type { PaymentOptions, SupplierPayment } from "@/lib/api/types";
import { amount, date, dateTime, money, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { useToday } from "@/lib/use-today";
import { AllocateDialog, AllocationTable, invalidateSupplierFinance, useOpenInvoices, type AllocationInput } from "./shared";

function usePayment(id: string | undefined) {
  return useQuery<SupplierPayment>(id ? `${PATHS.supplierPayments}:${id}` : null, async () => (await api.get<{ data: SupplierPayment }>(`${PATHS.supplierPayments}/${id}`)).data);
}

export function PaymentsView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  const { can } = useSession();

  if (view === "new" && can("purchasing.payments.create")) return <PaymentForm key={id ?? "new"} initialSupplier={id ?? ""} onExit={() => go("")} onSaved={(p) => go(`view/${p.id}`)} />;
  if (view === "view" && id) return <PaymentDetail key={id} id={id} go={go} />;
  return <PaymentList go={go} />;
}

/* ───────────────────────────── list ───────────────────────────── */

function PaymentList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const suppliers = useSuppliers();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [supplier, setSupplier] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = { status: status || undefined, supplier_id: supplier || undefined, date_from: from || undefined, date_to: to || undefined };
  const payments = useQuery<SupplierPayment[]>(`${PATHS.supplierPayments}:list:${JSON.stringify(filters)}`, () => fetchAll<SupplierPayment>(PATHS.supplierPayments, filters, 100, 10));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (payments.data ?? []).filter((p) => !t || [p.payment_number, p.reference ?? "", p.supplier?.name ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [payments.data, q]);

  const posted = rows.filter((p) => p.status === "posted");
  const paidTotal = posted.reduce((a, p) => a + num(p.amount), 0);
  const unallocated = posted.reduce((a, p) => a + num(p.unallocated_amount), 0);
  const filtersOn = !!(q || status || supplier || from || to);

  const columns: Column<SupplierPayment>[] = [
    { key: "number", header: "Payment", sortValue: (p) => p.payment_number, cell: (p) => <span className="font-mono text-[12px] font-medium text-accent">{p.payment_number}</span> },
    { key: "date", header: "Date", sortValue: (p) => p.payment_date, cell: (p) => <span className="tnum">{date(p.payment_date)}</span> },
    { key: "supplier", header: "Supplier", sortValue: (p) => p.supplier?.name ?? "", cell: (p) => <span className="font-medium">{p.supplier?.name}</span> },
    { key: "method", header: "Paid from", hideBelow: "lg", sortValue: (p) => p.cash_bank_account?.name ?? "", cell: (p) => `${p.payment_method?.name ?? ""} · ${p.cash_bank_account?.name ?? ""}` },
    { key: "amount", header: "Amount (LKR)", align: "right", sortValue: (p) => num(p.amount), cell: (p) => <span className="font-medium">{amount(num(p.amount))}</span> },
    { key: "left", header: "Unallocated", align: "right", hideBelow: "md", sortValue: (p) => num(p.unallocated_amount), cell: (p) => (p.status === "posted" ? amount(num(p.unallocated_amount)) : "—") },
    { key: "status", header: "Status", sortValue: (p) => p.status, cell: (p) => <StatusBadge status={p.status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (p) => (
        <Button
          size="sm"
          variant="ghost"
          icon={Eye}
          aria-label={`View ${p.payment_number}`}
          onClick={(e) => {
            e.stopPropagation();
            go(`view/${p.id}`);
          }}
        >
          <span className="hidden xl:inline">View</span>
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Supplier Payments" }]}
        title="Supplier Payments"
        description="Pay suppliers from a cash or bank account and apply the money to their invoices."
        actions={
          can("purchasing.payments.create") ? (
            <Button variant="primary" icon={Plus} onClick={() => go("new")}>
              New payment
            </Button>
          ) : undefined
        }
      />
      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Paid (shown)" value={moneyShort(paidTotal)} icon={HandCoins} tone="success" note={`${posted.length} posted payment${posted.length === 1 ? "" : "s"}`} />
        <StatCard label="Not yet applied" value={moneyShort(unallocated)} icon={Wallet} tone={unallocated > 0 ? "warning" : "success"} note={unallocated > 0 ? "Supplier advances" : "All applied"} />
      </div>
      <Card>
        <Toolbar right={<span className="tnum">{rows.length} payments</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Payment no., supplier, reference…" className="sm:w-64" label="Search payments" />
          <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
            <option value="">Any status</option>
            <option value="posted">Posted</option>
            <option value="reversed">Reversed</option>
          </Select>
          <Select aria-label="Filter by supplier" value={supplier} onChange={(e) => setSupplier(e.target.value)} className="sm:w-48">
            <option value="">All suppliers</option>
            {(suppliers.data ?? []).map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
        </Toolbar>
        <QueryGate query={payments}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(p) => p.id}
            onRowClick={(p) => go(`view/${p.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Supplier payments"
            empty={<EmptyState icon={HandCoins} title={filtersOn ? "No payments match these filters" : "No supplier payments yet"} description={filtersOn ? "Adjust or clear the filters." : "Record a payment when you settle a supplier invoice."} />}
          />
        </QueryGate>
      </Card>
    </>
  );
}

/* ───────────────────────────── new payment ───────────────────────────── */

type Mode = "auto" | "manual" | "none";

function PaymentForm({ initialSupplier, onExit, onSaved }: { initialSupplier: string; onExit: () => void; onSaved: (p: SupplierPayment) => void }) {
  const toast = useToast();
  const today = useToday();
  const suppliers = useSuppliers();
  const options = useQuery<PaymentOptions>(PATHS.paymentOptions, async () => (await api.get<{ data: PaymentOptions }>(PATHS.paymentOptions)).data);
  const [supplierId, setSupplierId] = useState(initialSupplier);
  const [payDate, setPayDate] = useState("");
  const [method, setMethod] = useState("");
  const [account, setAccount] = useState("");
  const [paid, setPaid] = useState(NaN);
  const [reference, setReference] = useState("");
  const [chequeDate, setChequeDate] = useState("");
  const [notes, setNotes] = useState("");
  const [mode, setMode] = useState<Mode>("auto");
  const [manual, setManual] = useState<AllocationInput>({});
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const open = useOpenInvoices(supplierId || undefined);
  const openTotal = (open.data ?? []).reduce((a, i) => a + num(i.balance_due), 0);
  const methodOpt = options.data?.payment_methods.find((m) => m.code === (method || options.data?.payment_methods[0]?.code));
  const methodCode = methodOpt?.code ?? "";
  const accountId = account || options.data?.cash_bank_accounts[0]?.id || "";
  const dateValue = payDate || today || "";
  const manualTotal = Object.values(manual).reduce((a, n) => a + n, 0);

  const save = async () => {
    const e: Record<string, string> = {};
    if (!supplierId) e.supplier = "Select the supplier.";
    if (!(paid > 0)) e.amount = "Enter the amount paid.";
    if (!dateValue) e.date = "Enter the payment date.";
    if (!methodCode) e.method = "Select a payment method.";
    if (!accountId) e.account = "Select the account paid from.";
    if (methodOpt?.requires_reference && !reference.trim()) e.reference = "This method needs a reference (cheque or transfer number).";
    if (mode === "manual" && manualTotal > paid + 0.001) e.manual = "Allocations exceed the payment amount.";
    setErrors(e);
    if (Object.keys(e).length) {
      toast.error("Check the payment", "Complete the highlighted fields.");
      return;
    }
    setBusy(true);
    try {
      const saved = (
        await api.post<{ data: SupplierPayment }>(PATHS.supplierPayments, {
          supplier_id: supplierId,
          payment_date: dateValue,
          payment_method_id: methodCode,
          cash_bank_account_id: accountId,
          amount: paid.toFixed(2),
          reference: reference.trim() || null,
          cheque_date: methodOpt?.method_type === "cheque" && chequeDate ? chequeDate : undefined,
          notes: notes.trim() || null,
          auto_allocate: mode === "auto",
          allocations: mode === "manual" ? Object.entries(manual).map(([id, n]) => ({ purchase_invoice_id: id, amount: n.toFixed(2) })) : undefined,
        })
      ).data;
      invalidateSupplierFinance();
      invalidateLedgers();
      toast.success("Payment posted", `${saved.payment_number}: ${money(num(saved.amount))} paid.`);
      onSaved(saved);
    } catch (err) {
      toast.error("Payment not saved", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Supplier Payments", href: "/purchasing/payments" }, { label: "New payment" }]}
        title="New supplier payment"
        description="Posting records the payment straight away: the account is credited and the supplier's payable reduced."
        actions={
          <Button icon={ArrowLeft} variant="ghost" onClick={onExit}>
            Back
          </Button>
        }
      />
      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_320px]">
        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader title="Payment details" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Supplier" required error={errors.supplier}>
                {(p) => (
                  <SupplierPicker
                    id={p.id}
                    invalid={!!errors.supplier}
                    describedBy={p["aria-describedby"]}
                    suppliers={(suppliers.data ?? []).filter((s) => s.status === "active" || s.id === supplierId)}
                    value={supplierId}
                    onChange={(id) => {
                      setSupplierId(id);
                      setManual({});
                    }}
                  />
                )}
              </Field>
              <Field label="Amount paid (LKR)" required error={errors.amount} hint={supplierId && open.data ? `Open invoices total ${money(openTotal)}` : undefined}>
                {(p) => <NumberInput {...p} value={paid} invalid={!!errors.amount} onValueChange={setPaid} />}
              </Field>
              <Field label="Payment date" required error={errors.date}>
                {(p) => <DateInput {...p} value={dateValue} max={today ?? undefined} onChange={(e) => setPayDate(e.target.value)} />}
              </Field>
              <Field label="Method" required error={errors.method}>
                {(p) => (
                  <Select {...p} value={methodCode} onChange={(e) => setMethod(e.target.value)}>
                    {(options.data?.payment_methods ?? []).map((m) => (
                      <option key={m.code} value={m.code}>
                        {m.name}
                      </option>
                    ))}
                  </Select>
                )}
              </Field>
              <Field label="Paid from" required error={errors.account}>
                {(p) => (
                  <Select {...p} value={accountId} onChange={(e) => setAccount(e.target.value)}>
                    {(options.data?.cash_bank_accounts ?? []).map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.name} ({a.code})
                      </option>
                    ))}
                  </Select>
                )}
              </Field>
              <Field label="Reference" required={!!methodOpt?.requires_reference} error={errors.reference} hint={methodOpt?.method_type === "cheque" ? "Cheque number only (max 30 characters)" : "Cheque or transfer number"}>
                {(p) => <Input {...p} value={reference} maxLength={methodOpt?.method_type === "cheque" ? 30 : 100} onChange={(e) => setReference(e.target.value)} invalid={!!errors.reference} />}
              </Field>
              {methodOpt?.method_type === "cheque" && (
                <Field label="Cheque date" hint="Leave empty if dated today. A later date makes it post-dated.">
                  {(p) => <DateInput {...p} value={chequeDate} onChange={(e) => setChequeDate(e.target.value)} />}
                </Field>
              )}
              <Field label="Notes" span="full">
                {(p) => <Textarea {...p} value={notes} maxLength={1000} onChange={(e) => setNotes(e.target.value)} />}
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader title="Apply to invoices" />
            <CardBody className="space-y-4">
              <Select aria-label="Allocation" value={mode} onChange={(e) => setMode(e.target.value as Mode)} className="sm:w-80">
                <option value="auto">Oldest due invoices first (automatic)</option>
                <option value="manual">Choose invoices and amounts</option>
                <option value="none">Do not apply (supplier advance)</option>
              </Select>
              {mode === "manual" &&
                (!supplierId ? (
                  <p className="text-[13px] text-fg-muted">Select a supplier first.</p>
                ) : open.data && open.data.length === 0 ? (
                  <Notice tone="info" title="No open invoices">
                    This supplier has no posted invoice with a balance. The money will be kept as an advance.
                  </Notice>
                ) : (
                  <>
                    <AllocationTable invoices={open.data ?? []} value={manual} onChange={setManual} available={Number.isFinite(paid) ? paid : 0} />
                    {errors.manual && <p className="text-[12px] text-danger">{errors.manual}</p>}
                  </>
                ))}
              {mode === "auto" && <p className="text-[13px] text-fg-muted">Any amount above the open invoices stays as a supplier advance.</p>}
            </CardBody>
          </Card>
        </div>

        <div className="xl:sticky xl:top-4 xl:self-start">
          <Card>
            <CardHeader title="Summary" />
            <CardBody className="space-y-3">
              <div className="flex justify-between border-b border-border pb-3 font-display text-[18px] font-semibold">
                <span>Paying</span>
                <span className="tnum">{money(Number.isFinite(paid) ? paid : 0)}</span>
              </div>
              <Button className="w-full" variant="primary" icon={Save} loading={busy} onClick={() => void save()}>
                Post payment
              </Button>
              <p className="text-[12px] text-fg-subtle">A posted payment cannot be edited. It can be reversed.</p>
            </CardBody>
          </Card>
        </div>
      </div>
    </>
  );
}

/** Cash and bank screens read the ledger, so they must refetch after a payment. */
function invalidateLedgers() {
  void import("@/lib/api/query").then((m) => m.invalidate("accounting/cash-bank-accounts"));
}

/* ───────────────────────────── detail ───────────────────────────── */

function PaymentDetail({ id, go }: { id: string; go: (h: string) => void }) {
  const toast = useToast();
  const { can } = useSession();
  const payment = usePayment(id);
  const [reversing, setReversing] = useState(false);
  const [allocating, setAllocating] = useState(false);
  const [busy, setBusy] = useState(false);

  const reverse = async (reason: string) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.supplierPayments}/${id}/reverse`, { reason });
      invalidateSupplierFinance();
      invalidateLedgers();
      await payment.refetch();
      toast.success("Payment reversed", "Invoice balances were restored.");
    } catch (err) {
      toast.error("Not reversed", errorMessage(err));
    } finally {
      setBusy(false);
      setReversing(false);
    }
  };

  return (
    <QueryGate query={payment}>
      {payment.data &&
        (() => {
          const p = payment.data;
          const left = num(p.unallocated_amount);
          return (
            <>
              <PageHeader
                crumbs={[{ label: "Purchasing" }, { label: "Supplier Payments", href: "/purchasing/payments" }, { label: p.payment_number }]}
                title={p.payment_number}
                description={`${p.supplier?.name ?? "Supplier"} · ${money(num(p.amount))}`}
                actions={
                  <>
                    <Button variant="ghost" icon={ArrowLeft} onClick={() => go("")}>
                      Back
                    </Button>
                    {p.status === "posted" && can("purchasing.payments.create") && (
                      <Button variant="ghost" icon={Undo2} className="text-danger hover:text-danger" onClick={() => setReversing(true)}>
                        Reverse
                      </Button>
                    )}
                    {p.status === "posted" && left > 0 && can("purchasing.payments.create") && (
                      <Button icon={HandCoins} onClick={() => setAllocating(true)}>
                        Allocate {money(left)}
                      </Button>
                    )}
                    <Button icon={Printer} onClick={() => window.print()}>
                      Print
                    </Button>
                  </>
                }
              />
              {p.status === "reversed" && (
                <Notice tone="danger" icon={Info} title="Reversed" className="no-print mb-4">
                  {p.reversal_reason ?? "This payment was reversed."} The accounts and invoice balances were restored.
                </Notice>
              )}
              {p.status === "posted" && left > 0 && (
                <Notice tone="warning" icon={Info} title={`${money(left)} not applied to an invoice`} className="no-print mb-4">
                  It is held as an advance on the supplier&apos;s account until you allocate it.
                </Notice>
              )}
              <Card className="print-area">
                <CardHeader title="Payment" actions={<StatusBadge status={p.status} />} />
                <CardBody>
                  <DetailList
                    items={[
                      ["Supplier", p.supplier?.name ?? "—"],
                      ["Payment date", date(p.payment_date)],
                      ["Method", p.payment_method?.name ?? "—"],
                      ["Paid from", p.cash_bank_account ? `${p.cash_bank_account.name} (${p.cash_bank_account.code})` : "—"],
                      ["Reference", p.reference || "—"],
                      ["Amount", money(num(p.amount))],
                      ["Applied to invoices", money(num(p.allocated_amount))],
                      ["Not applied", money(left)],
                      ["Posted", dateTime(p.posted_at)],
                      ["Notes", p.notes || "—"],
                    ]}
                  />
                  <h3 className="mb-2 mt-6 text-[13px] font-semibold">Applied to</h3>
                  {(p.allocations ?? []).length === 0 ? (
                    <p className="text-[13px] text-fg-muted">No invoice has been paid with this payment.</p>
                  ) : (
                    <table className="w-full text-[13px]">
                      <thead className="text-left text-[11px] font-semibold uppercase tracking-wider text-fg-muted">
                        <tr>
                          <th className="py-2">Invoice</th>
                          <th className="py-2">Supplier ref.</th>
                          <th className="py-2 text-right">Amount</th>
                        </tr>
                      </thead>
                      <tbody>
                        {(p.allocations ?? []).map((a) => (
                          <tr key={a.purchase_invoice_id} className="border-t border-border">
                            <td className="py-2 font-mono text-[12px]">{a.invoice_number}</td>
                            <td className="py-2">{a.supplier_invoice_number}</td>
                            <td className="py-2 text-right font-medium tnum">{amount(num(a.amount))}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  )}
                </CardBody>
              </Card>
              <CancelDialog open={reversing} busy={busy} confirmLabel="Reverse payment" title="Reverse this payment?" message="The money returns to the account, the supplier's payable is restored and the allocated invoices become unpaid again." onCancel={() => setReversing(false)} onConfirm={(reason) => void reverse(reason)} />
              <AllocateDialog
                payment={p}
                open={allocating}
                onClose={() => {
                  setAllocating(false);
                  void payment.refetch();
                }}
              />
            </>
          );
        })()}
    </QueryGate>
  );
}
