"use client";

import { Plus, Trash2 } from "lucide-react";
import { useState } from "react";
import { CustomerPicker } from "@/components/erp/customer-picker";
import { ProductPicker } from "@/components/erp/product-picker";
import { Button, IconButton } from "@/components/ui/button";
import { Field, NumberInput, Select, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useCustomers, useProducts, useWarehouses } from "@/lib/api/resources";
import type { SalesReturn } from "@/lib/api/types";
import { money, num } from "@/lib/format";
import { useToday } from "@/lib/use-today";

type Condition = "sellable" | "damaged" | "expired";

interface Line {
  key: number;
  productId: string;
  quantity: number;
  /** NaN means credit the current list price. */
  unitPrice: number;
  condition: Condition;
}

let lineSeq = 0;
const newLine = (): Line => ({ key: ++lineSeq, productId: "", quantity: NaN, unitPrice: NaN, condition: "expired" });

/** A return for goods with no invoice in the system (sold before it went live). Posts immediately. */
export function UnlinkedReturnDialog({ onClose }: { onClose: () => void }) {
  const toast = useToast();
  const today = useToday();
  const customers = useCustomers();
  const products = useProducts();
  const warehouses = useWarehouses();
  const [customerId, setCustomerId] = useState("");
  const [chosenWarehouseId, setWarehouseId] = useState("");
  const [lines, setLines] = useState<Line[]>([newLine()]);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const stores = (warehouses.data ?? []).filter((w) => w.is_active && w.is_sellable_stock);
  const warehouseId = chosenWarehouseId || stores[0]?.id || "";
  const setLine = (key: number, patch: Partial<Line>) => setLines((all) => all.map((l) => (l.key === key ? { ...l, ...patch } : l)));

  const submit = async () => {
    const filled = lines.filter((l) => l.productId);
    if (!customerId || !warehouseId || filled.length === 0 || filled.some((l) => !(l.quantity > 0))) {
      setError("Select the customer and warehouse, and give every product a quantity.");
      return;
    }
    setError("");
    setBusy(true);
    try {
      const saved = (
        await api.post<{ data: SalesReturn }>(PATHS.salesReturns, {
          customer_id: customerId,
          warehouse_id: warehouseId,
          return_date: today,
          reason: reason.trim() || null,
          items: filled.map((l) => {
            const product = (products.data ?? []).find((p) => p.id === l.productId);
            return {
              product_id: l.productId,
              unit_code: (product?.sales_unit ?? product?.base_unit)?.code,
              quantity: String(l.quantity),
              unit_price: l.unitPrice > 0 ? String(l.unitPrice) : null,
              stock_condition: l.condition,
            };
          }),
        })
      ).data;
      invalidate(PATHS.salesReturns, PATHS.reports, PATHS.balances, PATHS.movements);
      toast.success("Return posted", `${saved.return_number}: ${money(num(saved.grand_total))}`);
      onClose();
    } catch (err) {
      toast.error("Return not posted", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="xl"
      title="Return without invoice"
      description="For goods sold before this system. The value is credited to the customer's account. Resaleable goods go back into stock; expired or damaged goods go to the Returns & Damages store."
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit}>
            Post return
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Customer" required>
            {(p) => <CustomerPicker id={p.id} customers={customers.data ?? []} value={customerId} onChange={setCustomerId} />}
          </Field>
          <Field label="Return into warehouse" required>
            {(p) => (
              <Select {...p} value={warehouseId} onChange={(e) => setWarehouseId(e.target.value)}>
                {stores.map((w) => (
                  <option key={w.id} value={w.id}>
                    {w.name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
        </div>
        <div className="divide-y divide-border rounded-md border border-border">
          {lines.map((l, i) => (
            <div key={l.key} className="grid grid-cols-2 items-center gap-2 px-3 py-2 sm:grid-cols-[1fr_6rem_8rem_8rem_2rem]">
              <div className="col-span-2 min-w-0 sm:col-span-1">
                <ProductPicker products={products.data ?? []} value={l.productId} onChange={(productId) => setLine(l.key, { productId })} />
              </div>
              <NumberInput aria-label={`Quantity for line ${i + 1}`} placeholder="Qty" value={l.quantity} min={0} onValueChange={(quantity) => setLine(l.key, { quantity })} />
              <NumberInput aria-label={`Unit price for line ${i + 1}`} placeholder="List price" value={l.unitPrice} min={0} step={0.01} onValueChange={(unitPrice) => setLine(l.key, { unitPrice })} />
              <Select aria-label={`Condition for line ${i + 1}`} value={l.condition} onChange={(e) => setLine(l.key, { condition: e.target.value as Condition })}>
                <option value="expired">Expired (to Returns & Damages)</option>
                <option value="damaged">Damaged (to Returns & Damages)</option>
                <option value="sellable">Resaleable (back to stock)</option>
              </Select>
              <IconButton icon={Trash2} label={`Remove line ${i + 1}`} size="sm" disabled={lines.length === 1} onClick={() => setLines((all) => all.filter((x) => x.key !== l.key))} />
            </div>
          ))}
        </div>
        <Button size="sm" icon={Plus} onClick={() => setLines((all) => [...all, newLine()])}>
          Add product
        </Button>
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
