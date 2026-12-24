"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Field, NumberInput, Select, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { SalesInvoice, SalesReturn } from "@/lib/api/types";
import { money, num, qty } from "@/lib/format";
import { useToday } from "@/lib/use-today";

type Condition = "sellable" | "damaged" | "expired";

/** Records goods a customer gave back against a posted invoice. The return posts immediately. */
export function ReturnDialog({ invoice, open, onClose }: { invoice: SalesInvoice; open: boolean; onClose: () => void }) {
  const toast = useToast();
  const today = useToday();
  const items = (invoice.items ?? []).filter((i) => !i.is_free_issue || num(i.quantity) > 0);
  const [quantities, setQuantities] = useState<Record<number, number>>({});
  const [conditions, setConditions] = useState<Record<number, Condition>>({});
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [touched, setTouched] = useState(false);

  const lines = items
    .map((i) => ({ item: i, quantity: quantities[i.line_number] ?? 0, condition: conditions[i.line_number] ?? "expired" }))
    .filter((l) => Number.isFinite(l.quantity) && l.quantity > 0);
  const tooMany = lines.some((l) => l.quantity > num(l.item.quantity));
  const estimate = lines.reduce((sum, l) => sum + (num(l.item.line_total) * l.quantity) / num(l.item.quantity), 0);
  const error = touched && lines.length === 0 ? "Enter a quantity for at least one line." : tooMany ? "A quantity is more than was invoiced." : undefined;

  const submit = async () => {
    setTouched(true);
    if (lines.length === 0 || tooMany) return;
    setBusy(true);
    try {
      const saved = (
        await api.post<{ data: SalesReturn }>(PATHS.salesReturns, {
          sales_invoice_id: invoice.id,
          return_date: today,
          reason: reason.trim() || null,
          items: lines.map((l) => ({ line_number: l.item.line_number, quantity: String(l.quantity), stock_condition: l.condition })),
        })
      ).data;
      invalidate(PATHS.invoices, PATHS.salesReturns, PATHS.reports, PATHS.balances, PATHS.movements);
      toast.success("Return posted", `${saved.return_number}: ${money(num(saved.grand_total))}`);
      setQuantities({});
      setConditions({});
      setReason("");
      setTouched(false);
      onClose();
    } catch (err) {
      toast.error("Return not posted", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={`Return goods · ${invoice.invoice_number}`}
      description="Enter the quantity the customer returned. Resaleable goods go back into stock; expired or damaged goods go to the Returns & Damages store."
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit}>
            Post return {estimate > 0 ? `· ${money(estimate)}` : ""}
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        {invoice.items?.some((i) => i.is_scheme_free_issue) && (
          <Notice tone="warning">
            This invoice gave free goods. If the goods kept no longer earn them and they are not returned too, their value is deducted, so the credit can be less than shown.
          </Notice>
        )}
        <div className="divide-y divide-border rounded-md border border-border">
          {items.map((i) => (
            <div key={i.line_number} className="grid grid-cols-[1fr_6.5rem_7rem] items-center gap-2 px-3 py-2">
              <div className="min-w-0">
                <div className="truncate text-[13px] font-medium">{i.product_name}</div>
                <div className="text-[12px] text-fg-subtle">
                  {i.product_code} · invoiced {qty(num(i.quantity))}
                </div>
              </div>
              <NumberInput
                aria-label={`Return quantity for ${i.product_name}`}
                value={quantities[i.line_number] ?? 0}
                max={num(i.quantity)}
                onValueChange={(n) => setQuantities((q) => ({ ...q, [i.line_number]: n }))}
              />
              <Select
                aria-label={`Condition of ${i.product_name}`}
                value={conditions[i.line_number] ?? "expired"}
                onChange={(e) => setConditions((c) => ({ ...c, [i.line_number]: e.target.value as Condition }))}
              >
                <option value="expired">Expired (to Returns & Damages)</option>
                <option value="damaged">Damaged (to Returns & Damages)</option>
                <option value="sellable">Resaleable (back to stock)</option>
              </Select>
            </div>
          ))}
        </div>
        {error && (
          <p className="text-[12px] text-danger" role="alert">
            {error}
          </p>
        )}
        <Field label="Reason">{(p) => <Textarea {...p} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />}</Field>
      </div>
    </Dialog>
  );
}
