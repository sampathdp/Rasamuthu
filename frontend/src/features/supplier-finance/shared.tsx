"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/overlay";
import { NumberInput } from "@/components/ui/form";
import { Notice } from "@/components/ui/states";
import { StatusBadge } from "@/components/ui/badge";
import { api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { PurchaseInvoice, SupplierPayment } from "@/lib/api/types";
import { amount, date, money, num } from "@/lib/format";
import { useToast } from "@/components/ui/toast";

/** Posted invoices of a supplier that still have a balance, oldest due first. */
export function useOpenInvoices(supplierId: string | undefined) {
  return useQuery<PurchaseInvoice[]>(supplierId ? `${PATHS.purchaseInvoices}:open:${supplierId}` : null, async () => {
    const rows = await fetchAll<PurchaseInvoice>(PATHS.purchaseInvoices, { supplier_id: supplierId, open_only: true });
    return rows.sort((a, b) => a.due_date.localeCompare(b.due_date));
  });
}

/** Refreshes every cached list a posted or reversed purchase document can change. */
export function invalidateSupplierFinance() {
  invalidate(PATHS.purchaseInvoices, PATHS.supplierPayments, PATHS.payables, PATHS.grns, "purchasing/suppliers");
}

export type AllocationInput = Record<string, number>;

/** Amount boxes for each open invoice, with a running "left to allocate" line. */
export function AllocationTable({
  invoices,
  value,
  onChange,
  available,
}: {
  invoices: PurchaseInvoice[];
  value: AllocationInput;
  onChange: (next: AllocationInput) => void;
  available: number;
}) {
  const total = Object.values(value).reduce((a, n) => a + (Number.isFinite(n) ? n : 0), 0);
  const left = available - total;
  return (
    <div>
      <div className="overflow-x-auto rounded-lg border border-border">
        <table className="w-full min-w-[520px] text-[13px]">
          <thead className="bg-surface-2 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-muted">
            <tr>
              <th className="px-3 py-2">Invoice</th>
              <th className="px-3 py-2">Due</th>
              <th className="px-3 py-2 text-right">Balance</th>
              <th className="w-36 px-3 py-2 text-right">Pay now</th>
            </tr>
          </thead>
          <tbody>
            {invoices.map((inv) => {
              const balance = num(inv.balance_due);
              const v = value[inv.id];
              const bad = Number.isFinite(v) && v > balance + 0.001;
              return (
                <tr key={inv.id} className="border-t border-border">
                  <td className="px-3 py-2">
                    <div className="font-mono text-[12px] font-medium text-accent">{inv.invoice_number}</div>
                    <div className="text-[11px] text-fg-subtle">Supplier ref {inv.supplier_invoice_number}</div>
                  </td>
                  <td className="px-3 py-2 tnum">{date(inv.due_date)}</td>
                  <td className="px-3 py-2 text-right tnum">{amount(balance)}</td>
                  <td className="px-3 py-2">
                    <NumberInput
                      aria-label={`Amount for ${inv.invoice_number}`}
                      value={v ?? NaN}
                      invalid={bad}
                      onValueChange={(n) => {
                        const next = { ...value };
                        if (Number.isFinite(n) && n > 0) next[inv.id] = n;
                        else delete next[inv.id];
                        onChange(next);
                      }}
                    />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      <p className={`mt-2 text-right text-[13px] tnum ${left < -0.001 ? "text-danger" : "text-fg-muted"}`}>
        {left < -0.001 ? "Over-allocated by " : "Left unallocated: "}
        <strong>{amount(Math.abs(left))}</strong>
      </p>
    </div>
  );
}

/** Allocates the unallocated part of a posted payment to open invoices. */
export function AllocateDialog({ payment, open, onClose }: { payment: SupplierPayment; open: boolean; onClose: () => void }) {
  const toast = useToast();
  const invoices = useOpenInvoices(open ? payment.supplier?.id : undefined);
  const [value, setValue] = useState<AllocationInput>({});
  const [busy, setBusy] = useState(false);
  const available = num(payment.unallocated_amount);
  const total = Object.values(value).reduce((a, n) => a + n, 0);

  const save = async () => {
    setBusy(true);
    try {
      await api.post(`${PATHS.supplierPayments}/${payment.id}/allocate`, {
        allocations: Object.entries(value).map(([id, n]) => ({ purchase_invoice_id: id, amount: n.toFixed(2) })),
      });
      invalidateSupplierFinance();
      toast.success("Payment allocated", `${payment.payment_number}: ${money(total)} applied.`);
      setValue({});
      onClose();
    } catch (err) {
      toast.error("Not allocated", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={`Allocate ${payment.payment_number}`}
      description={`${money(available)} is not yet applied to an invoice.`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Close
          </Button>
          <Button variant="primary" loading={busy} disabled={total <= 0 || total > available + 0.001} onClick={() => void save()}>
            Allocate {total > 0 ? money(total) : ""}
          </Button>
        </>
      }
    >
      {invoices.data && invoices.data.length === 0 ? (
        <Notice tone="info" title="No open invoices">
          This supplier has no posted invoice with a balance.
        </Notice>
      ) : (
        <AllocationTable invoices={invoices.data ?? []} value={value} onChange={setValue} available={available} />
      )}
    </Dialog>
  );
}

export function PaymentStatusBadge({ status }: { status: string }) {
  return <StatusBadge status={status} />;
}
