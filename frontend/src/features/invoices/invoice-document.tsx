"use client";

import { ArrowLeft, Ban, Banknote, Info, Pencil, Printer, Receipt, RotateCcw, Send } from "lucide-react";
import { useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { DocumentSheet, TotalsTable } from "@/components/erp/document";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useBranches, useCompany, useCustomers, useIssuer, useWarehouses } from "@/lib/api/resources";
import type { SalesInvoice } from "@/lib/api/types";
import { amount, date, dateTime, label, money, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { printReceipt, receiptHtml } from "./invoice-receipt";
import { ReceiptFormDialog } from "../collections/receipts-view";
import { ReturnDialog } from "../returns/return-dialog";

/**
 * Whether an invoice can be edited. The server refuses to replace one that has money or credits
 * against it, other than a cash sale's own receipt. Callers check the permission.
 */
export function isEditable(i: SalesInvoice): boolean {
  return i.status === "draft" || (i.status === "posted" && num(i.amount_credited) === 0 && (i.sale_type === "cash" || num(i.amount_paid) === 0));
}

export function InvoiceDocument({ invoice, onBack }: { invoice: SalesInvoice; onBack: () => void }) {
  const toast = useToast();
  const { can } = useSession();
  const defaultIssuer = useIssuer();
  const own = invoice.branch?.legal_name ? invoice.branch : undefined;
  const issuer = own
    ? {
        name: own.legal_name as string,
        lines: [
          [own.address_line1, own.address_line2, own.city].filter(Boolean).join(", "),
          own.phone ? `Tel ${own.phone}` : "",
          own.taxpayer_identification_number ? `TIN ${own.taxpayer_identification_number}` : "",
          own.vat_registration_number ? `VAT ${own.vat_registration_number}` : "",
        ].filter(Boolean),
      }
    : defaultIssuer;
  const customers = useCustomers();
  const warehouses = useWarehouses();
  const company = useCompany();
  const branches = useBranches();
  const [confirm, setConfirm] = useState<null | "post" | "cancel" | "reverse">(null);
  const [busy, setBusy] = useState(false);
  const [returning, setReturning] = useState(false);
  const [paying, setPaying] = useState(false);

  const customer = customers.data?.find((c) => c.id === invoice.customer?.id);
  const warehouse = warehouses.data?.find((w) => w.id === invoice.warehouse?.id);
  const address = customer?.addresses?.find((a) => a.address_type === "billing") ?? customer?.addresses?.[0];
  const draft = invoice.status === "draft";
  const posted = invoice.status === "posted";
  const credit = invoice.sale_type === "credit";
  const balance = num(invoice.balance_due);
  // A cash sale's own receipt is reversed with it; any other payment or credit must be removed first.
  const canReverse = posted && can("sales.invoices.cancel") && num(invoice.amount_credited) === 0 && (!credit || num(invoice.amount_paid) === 0);
  const items = invoice.items ?? [];
  const canEdit = can("sales.invoices.edit") && isEditable(invoice);

  const run = async (action: "post" | "cancel" | "reverse", body?: object) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.invoices}/${invoice.id}/${action}`, body);
      invalidate(PATHS.invoices, PATHS.reports, ...(action === "cancel" ? [] : [PATHS.balances, PATHS.movements]));
      const done = { post: "Invoice posted", cancel: "Invoice cancelled", reverse: "Invoice cancelled" }[action];
      toast.success(done, invoice.invoice_number);
    } catch (err) {
      const failed = { post: "Invoice not posted", cancel: "Invoice not cancelled", reverse: "Invoice not cancelled" }[action];
      toast.error(failed, errorMessage(err));
    } finally {
      setBusy(false);
      setConfirm(null);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Sales" }, { label: "Sales Invoices", href: "/sales/invoices" }, { label: invoice.invoice_number }]}
        title={invoice.invoice_number}
        description={`${invoice.customer?.name ?? "Customer"} · ${credit ? "Credit" : "Cash"} sale`}
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={onBack}>
              Back
            </Button>
            {draft && can("sales.invoices.cancel") && (
              <Button variant="ghost" icon={Ban} className="text-danger hover:text-danger" onClick={() => setConfirm("cancel")}>
                Cancel draft
              </Button>
            )}
            {canEdit && (
              <Button variant="ghost" icon={Pencil} onClick={() => (window.location.hash = `edit/${invoice.id}`)}>
                Edit
              </Button>
            )}
            {posted && can("sales.returns.create") && (
              <Button variant="ghost" icon={RotateCcw} onClick={() => setReturning(true)}>
                Return goods
              </Button>
            )}
            {canReverse && (
              <Button variant="ghost" icon={RotateCcw} className="text-danger hover:text-danger" onClick={() => setConfirm("reverse")}>
                Cancel invoice
              </Button>
            )}
            <Button
              icon={Receipt}
              onClick={() => printReceipt(receiptHtml(invoice, company.data, branches.data?.find((b) => b.is_head_office) ?? branches.data?.[0]))}
            >
              Print 80mm
            </Button>
            <Button icon={Printer} onClick={() => window.print()}>
              Print A4
            </Button>
            {posted && balance > 0 && can("collections.receipts.post") && (
              <Button variant="primary" icon={Banknote} onClick={() => setPaying(true)}>
                Record payment
              </Button>
            )}
            {draft && can("sales.invoices.post") && (
              <Button variant="primary" icon={Send} loading={busy && confirm === "post"} onClick={() => setConfirm("post")}>
                Post invoice
              </Button>
            )}
          </>
        }
      />

      <div className="no-print mb-4 space-y-2">
        {draft && (
          <Notice tone="warning" icon={Info} title="Draft: stock and customer balance not yet updated">
            Post the invoice to deduct stock from {invoice.warehouse?.name}
            {credit ? " and add it to the customer's outstanding balance" : ""}. {can("sales.invoices.edit") ? "" : " Only an administrator can edit a draft; otherwise cancel it and create a new invoice."}
          </Notice>
        )}
        {posted && (
          <Notice tone="success" icon={Info} title={`Posted ${dateTime(invoice.posted_at)}`}>
            Stock was deducted from {invoice.warehouse?.name} and the sale booked to the ledger.{canEdit ? " Editing reverses this invoice and posts a corrected one." : " This invoice cannot be edited."}
          </Notice>
        )}
        {invoice.status === "cancelled" && (
          <Notice tone="danger" icon={Info} title="Cancelled">
            This draft was cancelled before posting. It never affected stock or the customer balance.
          </Notice>
        )}
        {invoice.status === "reversed" && (
          <Notice tone="danger" icon={Info} title="Reversed">
            The stock, ledger and customer balance effects of this invoice have been reversed.
          </Notice>
        )}
      </div>

      <DocumentSheet
        issuer={issuer}
        docTitle={credit ? "Credit Invoice" : "Cash Invoice"}
        docNumber={invoice.invoice_number}
        status={
          <div className="flex gap-1.5 sm:justify-end">
            <StatusBadge status={invoice.status} />
            {posted && <StatusBadge status={invoice.payment_status} />}
          </div>
        }
        parties={[
          {
            title: "Bill to",
            lines: [
              invoice.customer?.name ?? "—",
              address?.line1 ?? "",
              address?.city ?? "",
              customer?.phone ? `Tel ${customer.phone}` : "",
              customer?.vat_registration_number ? `VAT ${customer.vat_registration_number}` : "",
              invoice.customer?.code ?? "",
            ],
          },
          {
            title: "Dispatched from",
            lines: [invoice.warehouse?.name ?? "—", warehouse?.address ?? "", invoice.sales_representative ? `Sales rep: ${invoice.sales_representative.name}` : ""],
          },
        ]}
        meta={[
          ["Invoice date", date(invoice.invoice_date)],
          ["Payment", credit ? "Credit" : "Cash"],
          ["Due date", credit ? date(invoice.due_date) : "On delivery"],
          ["Origin", label(invoice.origin)],
        ]}
        notes={invoice.notes ?? undefined}
        totals={
          <TotalsTable
            rows={[
              { label: "Gross", value: num(invoice.gross_total) },
              { label: "Discount", value: num(invoice.discount_total), negative: true },
              { label: invoice.prices_include_tax ? "Tax (included)" : "Tax", value: num(invoice.tax_total) },
              { label: "Total", value: num(invoice.grand_total), strong: true },
              ...(posted && num(invoice.amount_credited) > 0 ? [{ label: "Returns", value: num(invoice.amount_credited), negative: true }] : []),
              ...(posted && num(invoice.amount_paid) > 0 && balance > 0 ? [{ label: "Paid", value: num(invoice.amount_paid) }] : []),
              ...(posted && (credit || balance > 0) ? [{ label: "Balance due", value: balance }] : []),
            ]}
          />
        }
        signatures={["Prepared by", "Delivered by", "Customer signature"]}
        footerNote={invoice.prices_include_tax ? "Prices include tax." : "Tax is calculated on the net amount of each line."}
      >
        <div className="relative overflow-x-auto">
          <table className="w-full min-w-[600px] text-[13px]">
            <thead>
              <tr className="border-b border-fg text-left text-[11px] font-semibold uppercase tracking-wider">
                <th className="py-2 pr-2">#</th>
                <th className="py-2 pr-2">Item</th>
                <th className="py-2 pr-2 text-right">Qty</th>
                <th className="py-2 pr-2 text-right">Unit price</th>
                <th className="py-2 pr-2 text-right">Discount</th>
                <th className="py-2 pr-2 text-right">Tax</th>
                <th className="py-2 text-right">Amount</th>
              </tr>
            </thead>
            <tbody>
              {items.map((l) => (
                <tr key={l.line_number} className="border-b border-border">
                  <td className="py-2 pr-2 text-fg-subtle tnum">{l.line_number}</td>
                  <td className="py-2 pr-2">
                    <div className="font-medium">
                      {l.product_name ?? "Unknown product"}
                      {l.is_free_issue && <span className="ml-1.5 text-[11px] font-normal text-success">free issue</span>}
                    </div>
                    <div className="font-mono text-[11px] text-fg-subtle">{l.product_code}</div>
                  </td>
                  <td className="py-2 pr-2 text-right tnum">{qty(num(l.quantity))}</td>
                  <td className="py-2 pr-2 text-right tnum">{amount(num(l.unit_price))}</td>
                  <td className="py-2 pr-2 text-right tnum text-fg-muted">{num(l.discount_amount) ? amount(num(l.discount_amount)) : "—"}</td>
                  <td className="py-2 pr-2 text-right tnum text-fg-muted">{amount(num(l.tax_amount))}</td>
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
            <strong className="text-fg">{money(num(invoice.grand_total))}</strong>. Stock will be deducted from {invoice.warehouse?.name}
            {credit ? " and the total added to the customer's outstanding balance; the credit limit is checked again" : ""}. Once posted, only an administrator can change it.
          </>
        }
      />
      {paying && <ReceiptFormDialog invoice={invoice} onClose={() => setPaying(false)} />}
      <ReturnDialog key={invoice.id} invoice={invoice} open={returning} onClose={() => setReturning(false)} />
      <CancelDialog
        open={confirm === "cancel"}
        busy={busy}
        title="Cancel draft invoice?"
        message="The draft is kept for the record but can no longer be posted. No stock or customer balance is affected."
        onCancel={() => setConfirm(null)}
        onConfirm={(reason) => void run("cancel", { reason })}
      />
      <CancelDialog
        open={confirm === "reverse"}
        busy={busy}
        title="Cancel posted invoice?"
        confirmLabel="Cancel invoice"
        message={`Returns the stock at its original cost, reverses the journal and credits the customer's ledger${credit ? "" : ", and reverses the cash receipt"}. This cannot be undone.`}
        onCancel={() => setConfirm(null)}
        onConfirm={(reason) => void run("reverse", { reason })}
      />
    </>
  );
}
