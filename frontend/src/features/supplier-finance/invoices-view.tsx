"use client";

import { AlertTriangle, ArrowLeft, Ban, Eye, FileText, HandCoins, Info, Plus, Printer, Save, Send, Undo2 } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { DocumentSheet, TotalsTable } from "@/components/erp/document";
import { SupplierPicker } from "@/components/erp/supplier-picker";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, Field, Input, NumberInput, SearchInput, Select, Textarea } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useIssuer, useSuppliers } from "@/lib/api/resources";
import type { PurchaseInvoice, UninvoicedLine } from "@/lib/api/types";
import { amount, date, dateTime, money, moneyShort, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { useToday } from "@/lib/use-today";
import { invalidateSupplierFinance } from "./shared";

function useInvoice(id: string | undefined) {
  return useQuery<PurchaseInvoice>(id ? `${PATHS.purchaseInvoices}:${id}` : null, async () => (await api.get<{ data: PurchaseInvoice }>(`${PATHS.purchaseInvoices}/${id}`)).data);
}

export function InvoicesView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  const { can } = useSession();

  if (view === "new" && can("purchasing.create")) return <InvoiceEditor key={id ?? "new"} initialSupplier={id ?? ""} onExit={() => go("")} onSaved={(i) => go(`view/${i.id}`)} />;
  if (view === "view" && id) return <InvoiceDetail key={id} id={id} go={go} />;
  return <InvoiceList go={go} />;
}

/* ───────────────────────────── list ───────────────────────────── */

function InvoiceList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const suppliers = useSuppliers();
  const today = useToday();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [payStatus, setPayStatus] = useState("");
  const [supplier, setSupplier] = useState("");

  const filters = { status: status || undefined, payment_status: payStatus || undefined, supplier_id: supplier || undefined };
  const invoices = useQuery<PurchaseInvoice[]>(`${PATHS.purchaseInvoices}:list:${JSON.stringify(filters)}`, () => fetchAll<PurchaseInvoice>(PATHS.purchaseInvoices, filters, 100, 10));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (invoices.data ?? []).filter((i) => !t || [i.invoice_number, i.supplier_invoice_number, i.supplier?.name ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [invoices.data, q]);

  const open = rows.filter((i) => i.status === "posted" && num(i.balance_due) > 0);
  const openTotal = open.reduce((a, i) => a + num(i.balance_due), 0);
  const overdue = open.filter((i) => today && i.due_date < today);
  const overdueTotal = overdue.reduce((a, i) => a + num(i.balance_due), 0);
  const drafts = rows.filter((i) => i.status === "draft").length;
  const filtersOn = !!(q || status || payStatus || supplier);

  const columns: Column<PurchaseInvoice>[] = [
    {
      key: "number",
      header: "Invoice",
      sortValue: (i) => i.invoice_number,
      cell: (i) => (
        <div>
          <div className="font-mono text-[12px] font-medium text-accent">{i.invoice_number}</div>
          <div className="text-[11px] text-fg-subtle">Supplier ref {i.supplier_invoice_number}</div>
        </div>
      ),
    },
    { key: "date", header: "Date", sortValue: (i) => i.invoice_date, cell: (i) => <span className="tnum">{date(i.invoice_date)}</span> },
    { key: "supplier", header: "Supplier", sortValue: (i) => i.supplier?.name ?? "", cell: (i) => <span className="font-medium">{i.supplier?.name}</span> },
    {
      key: "due",
      header: "Due",
      sortValue: (i) => i.due_date,
      hideBelow: "md",
      cell: (i) => {
        const late = i.status === "posted" && num(i.balance_due) > 0 && !!today && i.due_date < today;
        return <span className={`tnum ${late ? "font-medium text-danger" : ""}`}>{date(i.due_date)}</span>;
      },
    },
    { key: "total", header: "Total (LKR)", align: "right", sortValue: (i) => num(i.grand_total), cell: (i) => <span className="font-medium">{amount(num(i.grand_total))}</span> },
    { key: "balance", header: "Balance", align: "right", hideBelow: "lg", sortValue: (i) => num(i.balance_due), cell: (i) => (i.status === "posted" ? amount(num(i.balance_due)) : "—") },
    { key: "status", header: "Status", sortValue: (i) => i.status, cell: (i) => (i.status === "posted" ? <StatusBadge status={i.payment_status} /> : <StatusBadge status={i.status} />) },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (i) => (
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
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Supplier Invoices" }]}
        title="Supplier Invoices"
        description="Match supplier bills to goods received. Posting moves the amount from goods received not invoiced to accounts payable."
        actions={
          can("purchasing.create") ? (
            <Button variant="primary" icon={Plus} onClick={() => go("new")}>
              New invoice
            </Button>
          ) : undefined
        }
      />
      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Unpaid balance" value={moneyShort(openTotal)} icon={HandCoins} tone="info" note={`${open.length} open invoice${open.length === 1 ? "" : "s"}`} />
        <StatCard label="Overdue" value={moneyShort(overdueTotal)} icon={AlertTriangle} tone={overdue.length ? "danger" : "success"} note={overdue.length ? `${overdue.length} past due` : "Nothing overdue"} />
        <StatCard label="Draft invoices" value={String(drafts)} icon={FileText} tone={drafts ? "warning" : "success"} note={drafts ? "Awaiting posting" : "Nothing pending"} />
      </div>
      <Card>
        <Toolbar right={<span className="tnum">{rows.length} invoices</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Invoice no., supplier, reference…" className="sm:w-64" label="Search invoices" />
          <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
            <option value="">Any status</option>
            <option value="draft">Draft</option>
            <option value="posted">Posted</option>
            <option value="cancelled">Cancelled</option>
            <option value="reversed">Reversed</option>
          </Select>
          <Select aria-label="Filter by payment" value={payStatus} onChange={(e) => setPayStatus(e.target.value)} className="sm:w-32">
            <option value="">Any payment</option>
            <option value="unpaid">Unpaid</option>
            <option value="partial">Partial</option>
            <option value="paid">Paid</option>
          </Select>
          <Select aria-label="Filter by supplier" value={supplier} onChange={(e) => setSupplier(e.target.value)} className="sm:w-48">
            <option value="">All suppliers</option>
            {(suppliers.data ?? []).map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Toolbar>
        <QueryGate query={invoices}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(i) => i.id}
            onRowClick={(i) => go(`view/${i.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Supplier invoices"
            empty={
              <EmptyState
                icon={FileText}
                title={filtersOn ? "No invoices match these filters" : "No supplier invoices yet"}
                description={filtersOn ? "Adjust or clear the filters." : "Record a supplier bill once its goods are received on a GRN."}
              />
            }
          />
        </QueryGate>
      </Card>
    </>
  );
}

/* ───────────────────────────── editor ───────────────────────────── */

interface Pick {
  qty: number;
}
const lineKey = (l: UninvoicedLine) => `${l.grn_id}:${l.line_number}`;

function InvoiceEditor({ initialSupplier, onExit, onSaved }: { initialSupplier: string; onExit: () => void; onSaved: (i: PurchaseInvoice) => void }) {
  const toast = useToast();
  const today = useToday();
  const suppliers = useSuppliers();
  const [supplierId, setSupplierId] = useState(initialSupplier);
  const [ref, setRef] = useState("");
  const [invoiceDate, setInvoiceDate] = useState("");
  const [dueDate, setDueDate] = useState("");
  const [notes, setNotes] = useState("");
  const [picks, setPicks] = useState<Record<string, Pick>>({});
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const lines = useQuery<UninvoicedLine[]>(supplierId ? `purchasing/suppliers/${supplierId}/uninvoiced-lines` : null, async () => (await api.get<{ data: UninvoicedLine[] }>(`purchasing/suppliers/${supplierId}/uninvoiced-lines`)).data);
  const supplier = suppliers.data?.find((s) => s.id === supplierId);
  const dateValue = invoiceDate || today || "";
  const chosen = (lines.data ?? []).filter((l) => picks[lineKey(l)]);
  const total = chosen.reduce((a, l) => a + (picks[lineKey(l)].qty > 0 ? picks[lineKey(l)].qty * num(l.unit_cost) : 0), 0);

  const toggle = (l: UninvoicedLine, on: boolean) => {
    const next = { ...picks };
    if (on) next[lineKey(l)] = { qty: num(l.remaining_quantity) };
    else delete next[lineKey(l)];
    setPicks(next);
  };

  const validate = () => {
    const e: Record<string, string> = {};
    if (!supplierId) e.supplier = "Select the supplier.";
    if (!ref.trim()) e.ref = "Enter the supplier's invoice number.";
    if (!dateValue) e.date = "Enter the invoice date.";
    if (dueDate && dateValue && dueDate < dateValue) e.due = "Due date cannot be before the invoice date.";
    if (!chosen.length) e.lines = "Tick at least one received line to invoice.";
    for (const l of chosen) {
      const q = picks[lineKey(l)].qty;
      if (!(q > 0)) e[lineKey(l)] = "Enter a quantity above zero.";
      else if (q > num(l.remaining_quantity) + 0.00005) e[lineKey(l)] = `Only ${qty(num(l.remaining_quantity))} left to invoice.`;
    }
    return e;
  };

  const save = async (thenPost: boolean) => {
    const e = validate();
    setErrors(e);
    if (Object.keys(e).length) {
      toast.error("Check the invoice", "Complete the highlighted fields.");
      return;
    }
    setBusy(true);
    let saved: PurchaseInvoice;
    try {
      saved = (
        await api.post<{ data: PurchaseInvoice }>(PATHS.purchaseInvoices, {
          supplier_id: supplierId,
          supplier_invoice_number: ref.trim(),
          invoice_date: dateValue,
          due_date: dueDate || null,
          notes: notes.trim() || null,
          items: chosen.map((l) => ({ grn_id: l.grn_id, line_number: l.line_number, quantity: String(Number(picks[lineKey(l)].qty.toFixed(4))) })),
        })
      ).data;
    } catch (err) {
      setBusy(false);
      if (err instanceof ApiError && err.code === "VALIDATION_FAILED") {
        const f = err.fieldErrors;
        setErrors({ ref: f.supplier_invoice_number ?? "", date: f.invoice_date ?? "", due: f.due_date ?? "" });
      }
      toast.error("Invoice not saved", errorMessage(err));
      return;
    }
    invalidateSupplierFinance();
    if (!thenPost) {
      setBusy(false);
      toast.success("Invoice saved as draft", saved.invoice_number);
      onSaved(saved);
      return;
    }
    try {
      saved = (await api.post<{ data: PurchaseInvoice }>(`${PATHS.purchaseInvoices}/${saved.id}/post`)).data;
      invalidateSupplierFinance();
      toast.success("Invoice posted", `${saved.invoice_number}: ${money(num(saved.grand_total))} added to payables.`);
    } catch (err) {
      toast.error("Saved as draft but not posted", errorMessage(err));
    } finally {
      setBusy(false);
    }
    onSaved(saved);
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Supplier Invoices", href: "/purchasing/invoices" }, { label: "New invoice" }]}
        title="New supplier invoice"
        description="Pick the received lines this supplier bill covers. Lines are priced at the GRN cost."
        actions={
          <Button icon={ArrowLeft} variant="ghost" onClick={onExit}>
            Back
          </Button>
        }
      />
      {Object.keys(errors).some((k) => errors[k]) && (
        <Notice tone="danger" icon={AlertTriangle} title="Some details need attention" className="mb-4">
          {errors.lines ?? "Fix the highlighted fields below, then save again."}
        </Notice>
      )}
      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_320px]">
        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader title="Bill details" />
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
                      setPicks({});
                    }}
                  />
                )}
              </Field>
              <Field label="Supplier invoice no." required error={errors.ref} hint="As printed on the supplier's bill">
                {(p) => <Input {...p} value={ref} maxLength={60} onChange={(e) => setRef(e.target.value)} invalid={!!errors.ref} />}
              </Field>
              <Field label="Invoice date" required error={errors.date}>
                {(p) => <DateInput {...p} value={dateValue} max={today ?? undefined} onChange={(e) => setInvoiceDate(e.target.value)} />}
              </Field>
              <Field label="Due date" error={errors.due} hint={supplier ? `Leave empty to use ${supplier.credit_days ?? 0} credit days` : "Leave empty to use the supplier's credit days"}>
                {(p) => <DateInput {...p} value={dueDate} onChange={(e) => setDueDate(e.target.value)} />}
              </Field>
              <Field label="Notes" span="full">
                {(p) => <Textarea {...p} value={notes} maxLength={1000} onChange={(e) => setNotes(e.target.value)} />}
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader title="Received lines waiting for an invoice" />
            <CardBody>
              {!supplierId ? (
                <p className="text-[13px] text-fg-muted">Select a supplier to see their uninvoiced GRN lines.</p>
              ) : lines.data && lines.data.length === 0 ? (
                <Notice tone="info" title="Nothing to invoice">
                  This supplier has no posted GRN lines left to invoice. Post a GRN first.
                </Notice>
              ) : (
                <QueryGate query={lines}>
                  <div className="overflow-x-auto rounded-lg border border-border">
                    <table className="w-full min-w-[640px] text-[13px]">
                      <thead className="bg-surface-2 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-muted">
                        <tr>
                          <th className="w-10 px-3 py-2" />
                          <th className="px-3 py-2">GRN</th>
                          <th className="px-3 py-2">Item</th>
                          <th className="px-3 py-2 text-right">Left</th>
                          <th className="px-3 py-2 text-right">Unit cost</th>
                          <th className="w-32 px-3 py-2 text-right">Invoice qty</th>
                          <th className="px-3 py-2 text-right">Amount</th>
                        </tr>
                      </thead>
                      <tbody>
                        {(lines.data ?? []).map((l) => {
                          const k = lineKey(l);
                          const pick = picks[k];
                          return (
                            <tr key={k} className="border-t border-border">
                              <td className="px-3 py-2">
                                <input type="checkbox" aria-label={`Invoice ${l.product.name} from ${l.grn_number}`} checked={!!pick} onChange={(e) => toggle(l, e.target.checked)} className="size-4" />
                              </td>
                              <td className="px-3 py-2">
                                <div className="font-mono text-[12px]">{l.grn_number}</div>
                                <div className="text-[11px] text-fg-subtle">{date(l.received_date)}</div>
                              </td>
                              <td className="px-3 py-2">
                                <div className="font-medium">{l.product.name}</div>
                                <div className="font-mono text-[11px] text-fg-subtle">{l.product.code}</div>
                              </td>
                              <td className="px-3 py-2 text-right tnum">
                                {qty(num(l.remaining_quantity))} <span className="text-fg-subtle">{l.unit.code}</span>
                              </td>
                              <td className="px-3 py-2 text-right tnum">{amount(num(l.unit_cost))}</td>
                              <td className="px-3 py-2">
                                {pick ? (
                                  <NumberInput aria-label="Invoice quantity" value={pick.qty} invalid={!!errors[k]} onValueChange={(n) => setPicks({ ...picks, [k]: { qty: n } })} />
                                ) : (
                                  <span className="block text-right text-fg-subtle">—</span>
                                )}
                                {errors[k] && <p className="mt-1 text-right text-[11px] text-danger">{errors[k]}</p>}
                              </td>
                              <td className="px-3 py-2 text-right font-medium tnum">{pick && pick.qty > 0 ? amount(pick.qty * num(l.unit_cost)) : "—"}</td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                </QueryGate>
              )}
            </CardBody>
          </Card>
        </div>

        <div className="space-y-4 xl:sticky xl:top-4 xl:self-start">
          <Card>
            <CardHeader title="Summary" />
            <CardBody className="space-y-3">
              <div className="flex justify-between text-[13px]">
                <span className="text-fg-muted">Lines</span>
                <span className="tnum">{chosen.length}</span>
              </div>
              <div className="flex justify-between border-t border-border pt-3 font-display text-[18px] font-semibold">
                <span>Total</span>
                <span className="tnum">{money(total)}</span>
              </div>
              <p className="text-[12px] text-fg-subtle">Supplier tax is not recorded on this release. Totals are at GRN cost.</p>
              <Button className="w-full" icon={Save} loading={busy} onClick={() => void save(false)}>
                Save draft
              </Button>
              <Button className="w-full" variant="primary" icon={Send} loading={busy} onClick={() => void save(true)}>
                Save and post
              </Button>
            </CardBody>
          </Card>
        </div>
      </div>
    </>
  );
}

/* ───────────────────────────── detail ───────────────────────────── */

function InvoiceDetail({ id, go }: { id: string; go: (h: string) => void }) {
  const toast = useToast();
  const { can } = useSession();
  const issuer = useIssuer();
  const suppliers = useSuppliers();
  const invoice = useInvoice(id);
  const [confirm, setConfirm] = useState<null | "post" | "cancel" | "reverse">(null);
  const [busy, setBusy] = useState(false);

  const run = async (action: "post" | "cancel" | "reverse", body?: object) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.purchaseInvoices}/${id}/${action}`, body);
      invalidateSupplierFinance();
      await invoice.refetch();
      toast.success({ post: "Invoice posted", cancel: "Draft cancelled", reverse: "Invoice reversed" }[action]);
    } catch (err) {
      toast.error("Action failed", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirm(null);
    }
  };

  return (
    <QueryGate query={invoice}>
      {invoice.data &&
        (() => {
          const inv = invoice.data;
          const supplier = suppliers.data?.find((s) => s.id === inv.supplier?.id);
          const address = supplier?.addresses?.[0];
          const items = inv.items ?? [];
          const total = num(inv.grand_total);
          const paid = num(inv.amount_paid);
          const balance = num(inv.balance_due);
          return (
            <>
              <PageHeader
                crumbs={[{ label: "Purchasing" }, { label: "Supplier Invoices", href: "/purchasing/invoices" }, { label: inv.invoice_number }]}
                title={inv.invoice_number}
                description={`${inv.supplier?.name ?? "Supplier"} · supplier ref ${inv.supplier_invoice_number}`}
                actions={
                  <>
                    <Button variant="ghost" icon={ArrowLeft} onClick={() => go("")}>
                      Back
                    </Button>
                    {inv.status === "draft" && can("purchasing.create") && (
                      <Button variant="ghost" icon={Ban} className="text-danger hover:text-danger" onClick={() => setConfirm("cancel")}>
                        Cancel draft
                      </Button>
                    )}
                    {inv.status === "posted" && paid === 0 && can("purchasing.post") && (
                      <Button variant="ghost" icon={Undo2} className="text-danger hover:text-danger" onClick={() => setConfirm("reverse")}>
                        Reverse
                      </Button>
                    )}
                    <Button icon={Printer} onClick={() => window.print()}>
                      Print
                    </Button>
                    {inv.status === "posted" && balance > 0 && can("purchasing.payments.create") && inv.supplier && (
                      <Link href={`/purchasing/payments#new/${inv.supplier.id}`} className="inline-flex h-9 items-center gap-2 rounded-lg bg-accent px-3.5 text-[13px] font-medium text-white hover:opacity-90">
                        <HandCoins className="size-4" aria-hidden /> Pay supplier
                      </Link>
                    )}
                    {inv.status === "draft" && can("purchasing.post") && (
                      <Button variant="primary" icon={Send} onClick={() => setConfirm("post")}>
                        Post invoice
                      </Button>
                    )}
                  </>
                }
              />
              {inv.status === "draft" && (
                <Notice tone="warning" icon={Info} title="Draft: payables not yet updated" className="no-print mb-4">
                  Post this invoice to record the amount owed to {inv.supplier?.name}.
                </Notice>
              )}
              {inv.status === "posted" && (
                <Notice tone={balance > 0 ? "info" : "success"} icon={Info} title={`Posted ${dateTime(inv.posted_at)}`} className="no-print mb-4">
                  {balance > 0 ? `${money(balance)} is still owed, due ${date(inv.due_date)}.` : "Fully paid."}
                </Notice>
              )}
              {inv.status === "reversed" && (
                <Notice tone="danger" icon={Info} title="Reversed" className="no-print mb-4">
                  {inv.reversal_reason ?? "This invoice was reversed."} The GRN quantities are available to invoice again.
                </Notice>
              )}
              <DocumentSheet
                issuer={issuer}
                docTitle="Supplier Invoice"
                docNumber={inv.invoice_number}
                status={inv.status === "posted" ? <StatusBadge status={inv.payment_status} /> : <StatusBadge status={inv.status} />}
                parties={[{ title: "Supplier", lines: [inv.supplier?.name ?? "—", address?.line1 ?? "", address?.city ?? "", supplier?.phone ? `Tel ${supplier.phone}` : ""] }]}
                meta={[
                  ["Supplier ref.", inv.supplier_invoice_number],
                  ["Invoice date", date(inv.invoice_date)],
                  ["Due date", date(inv.due_date)],
                  ["Lines", String(items.length)],
                ]}
                notes={inv.notes ?? undefined}
                totals={
                  <TotalsTable
                    rows={[
                      { label: "Invoice total", value: total, strong: true },
                      ...(inv.status === "posted" ? [{ label: "Paid", value: paid, negative: true }, { label: "Balance due", value: balance, strong: true }] : []),
                    ]}
                  />
                }
                signatures={["Prepared by", "Authorised by"]}
                footerNote="Lines are priced at the goods received cost. Supplier tax is not recorded."
              >
                <div className="relative overflow-x-auto">
                  <table className="w-full min-w-[560px] text-[13px]">
                    <thead>
                      <tr className="border-b border-fg text-left text-[11px] font-semibold uppercase tracking-wider">
                        <th className="py-2 pr-2">#</th>
                        <th className="py-2 pr-2">Item</th>
                        <th className="py-2 pr-2">GRN</th>
                        <th className="py-2 pr-2 text-right">Qty</th>
                        <th className="py-2 pr-2 text-right">Unit cost</th>
                        <th className="py-2 text-right">Amount</th>
                      </tr>
                    </thead>
                    <tbody>
                      {items.map((l) => (
                        <tr key={l.line_number} className="border-b border-border">
                          <td className="py-2 pr-2 text-fg-subtle tnum">{l.line_number}</td>
                          <td className="py-2 pr-2">
                            <div className="font-medium">{l.product.name}</div>
                            <div className="font-mono text-[11px] text-fg-subtle">{l.product.code}</div>
                          </td>
                          <td className="py-2 pr-2 font-mono text-[12px]">{l.grn_number}</td>
                          <td className="py-2 pr-2 text-right tnum">
                            {qty(num(l.quantity))} <span className="text-fg-subtle">{l.unit.code}</span>
                          </td>
                          <td className="py-2 pr-2 text-right tnum">{amount(num(l.unit_price))}</td>
                          <td className="py-2 text-right font-medium tnum">{amount(num(l.line_total))}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </DocumentSheet>

              <ConfirmDialog
                open={confirm === "post"}
                onCancel={() => setConfirm(null)}
                onConfirm={() => void run("post")}
                title="Post this invoice?"
                confirmLabel="Post invoice"
                message={
                  <>
                    <strong className="text-fg">{money(total)}</strong> will be recorded as owed to {inv.supplier?.name}. A posted invoice cannot be edited; it can be reversed while no payment is allocated.
                  </>
                }
              />
              <CancelDialog open={confirm === "cancel"} busy={busy} title="Cancel draft invoice?" message="The draft is kept for the record but can no longer be posted." onCancel={() => setConfirm(null)} onConfirm={(reason) => void run("cancel", { reason })} />
              <CancelDialog open={confirm === "reverse"} busy={busy} confirmLabel="Reverse invoice" title="Reverse this invoice?" message="The payable is removed and the GRN lines can be invoiced again." onCancel={() => setConfirm(null)} onConfirm={(reason) => void run("reverse", { reason })} />
            </>
          );
        })()}
    </QueryGate>
  );
}
