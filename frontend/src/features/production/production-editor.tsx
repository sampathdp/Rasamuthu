"use client";

import { AlertTriangle, ArrowLeft, Plus, Save, Send, Trash2 } from "lucide-react";
import { useMemo, useState } from "react";
import { ProductPicker } from "@/components/erp/product-picker";
import { TotalsTable } from "@/components/erp/document";
import { Button, IconButton } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DateInput, Field, Input, NumberInput, Select, Textarea } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, byId, stockIndex, useAllCurrentPrices, useBalances, usePriceLists, useProducts, useWarehouses } from "@/lib/api/resources";
import type { Product, ProductType, ProductionEntry, Ref } from "@/lib/api/types";
import { amount, money, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

/** Types the company makes (mirrors ProductType::producible on the server). */
const PRODUCIBLE_PRODUCT_TYPES: ProductType[] = ["finished_good", "semi_finished"];

/** Warehouse types that may receive production output (mirrors WarehouseType::receivesProduction). */
const PRODUCTION_WAREHOUSE_TYPES = ["finished_goods", "packing", "work_in_progress", "general"];

interface Line {
  key: string;
  productId: string;
  unitId: string;
  qty: number;
  unitCost: number;
  /** Sale price per price list id. Missing = the current price; NaN = cleared. */
  prices: Record<string, number>;
}

interface Draft {
  date: string;
  warehouseId: string;
  batchRef: string;
  notes: string;
  lines: Line[];
}

type Errors = Record<string, string>;

let lineSeq = 0;
const newLine = (): Line => ({ key: `l${++lineSeq}`, productId: "", unitId: "", qty: NaN, unitCost: NaN, prices: {} });

/** Units a product can be entered in: its base unit plus its sales unit when different. */
function unitsFor(p: Product | undefined): Ref[] {
  if (!p) return [];
  const out: Ref[] = [];
  for (const u of [p.base_unit, p.sales_unit]) if (u && !out.some((x) => x.id === u.id)) out.push(u);
  return out;
}

/** Client checks that save a round trip; the server validates everything again. */
function validate(v: Draft): Errors {
  const e: Errors = {};
  if (!v.warehouseId) e.warehouseId = "Select the store the goods go into.";
  if (!v.date) e.date = "Enter the production date.";
  if (!v.lines.some((l) => l.productId)) e.lines = "Add at least one product made.";
  v.lines.forEach((l, i) => {
    if (!l.productId) return;
    if (!(l.qty > 0)) e[`line.${i}.qty`] = "Enter a quantity above zero.";
    if (!(l.unitCost >= 0)) e[`line.${i}.unitCost`] = "Enter the unit cost.";
  });
  return e;
}

/** Maps server field names (items.2.quantity) onto the form's names (line.2.qty). */
function mapServerErrors(fields: Record<string, string>, v: Draft): Errors {
  const filled = v.lines.map((l, i) => (l.productId ? i : -1)).filter((i) => i >= 0);
  const out: Errors = {};
  const top: Record<string, string> = {
    warehouse_id: "warehouseId",
    production_date: "date",
    batch_reference: "batchRef",
    notes: "notes",
    items: "lines",
  };
  const item: Record<string, string> = { product_id: "productId", unit_id: "productId", quantity: "qty", unit_cost: "unitCost" };
  for (const [field, message] of Object.entries(fields)) {
    if (top[field]) out[top[field]] = message;
    const m = /^items\.(\d+)\.(\w+)$/.exec(field);
    if (m) out[`line.${filled[Number(m[1])] ?? 0}.${item[m[2]] ?? "productId"}`] = message;
  }
  return out;
}

const decimal = (n: number, places: number) => String(Number(n.toFixed(places)));

export function ProductionEditor({
  entry,
  onExit,
  onSaved,
}: {
  entry: ProductionEntry | null;
  onExit: () => void;
  onSaved: (e: ProductionEntry) => void;
}) {
  const toast = useToast();
  const today = useToday();
  const { can } = useSession();
  const productsQuery = useProducts();
  const warehouses = useWarehouses();
  const balances = useBalances(can("inventory.view"));
  const showPrices = can("pricing.view");
  const mayPrice = can("pricing.manage");
  const priceLists = usePriceLists();
  const lists = useMemo(() => (showPrices ? (priceLists.data ?? []).filter((l) => l.is_active) : []), [showPrices, priceLists.data]);

  const [v, setV] = useState<Draft>(() =>
    entry
      ? {
          date: entry.production_date,
          warehouseId: entry.warehouse?.id ?? "",
          batchRef: entry.batch_reference ?? "",
          notes: entry.notes ?? "",
          lines: (entry.items ?? []).map((l) => ({ ...newLine(), productId: l.product.id, unitId: l.unit.id, qty: num(l.quantity), unitCost: num(l.unit_cost), prices: Object.fromEntries(l.prices.map((x) => [x.price_list.id, num(x.price)])) })),
        }
      : { date: "", warehouseId: "", batchRef: "", notes: "", lines: [newLine()] },
  );
  const [errors, setErrors] = useState<Errors>({});
  const [submitted, setSubmitted] = useState(false);
  const [confirmPost, setConfirmPost] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [confirmLeave, setConfirmLeave] = useState(false);
  const [busy, setBusy] = useState(false);

  const productionDate = v.date || today || "";
  const currentPrices = useAllCurrentPrices(productionDate || null, showPrices);
  const listPrice = (l: Line, listId: string) => {
    const found = currentPrices.data?.find((x) => x.price_list?.id === listId && x.product?.id === l.productId && x.unit?.id === l.unitId);
    return found ? num(found.price) : NaN;
  };
  const salePrice = (l: Line, listId: string) => (listId in l.prices ? l.prices[listId] : listPrice(l, listId));
  const products = useMemo(() => byId(productsQuery.data), [productsQuery.data]);
  const producible = useMemo(
    () => (productsQuery.data ?? []).filter((p) => p.status === "active" && p.is_stock_tracked && PRODUCIBLE_PRODUCT_TYPES.includes(p.product_type)),
    [productsQuery.data],
  );
  const stores = useMemo(
    () => (warehouses.data ?? []).filter((w) => w.is_active && PRODUCTION_WAREHOUSE_TYPES.includes(w.warehouse_type)),
    [warehouses.data],
  );
  const warehouseId = v.warehouseId || (entry ? "" : (stores.find((w) => w.warehouse_type === "finished_goods") ?? stores[0])?.id ?? "");
  const stock = useMemo(() => stockIndex(balances.data, warehouseId), [balances.data, warehouseId]);
  const used = new Set(v.lines.map((l) => l.productId).filter(Boolean));
  const warehouse = stores.find((w) => w.id === warehouseId);
  const total = v.lines.reduce((a, l) => a + (l.productId && l.qty > 0 && l.unitCost >= 0 ? l.qty * l.unitCost : 0), 0);
  const filledCount = v.lines.filter((l) => l.productId).length;

  const current = (): Draft => ({ ...v, date: productionDate, warehouseId });
  const update = (next: Draft) => {
    setV(next);
    setDirty(true);
    if (submitted) setErrors(validate({ ...next, date: next.date || productionDate, warehouseId: next.warehouseId || warehouseId }));
  };
  const set = <K extends keyof Draft>(k: K, val: Draft[K]) => update({ ...v, [k]: val });
  const setLine = (i: number, patch: Partial<Line>) => update({ ...v, lines: v.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)) });

  const save = async (thenPost: boolean) => {
    const draft = current();
    const body = {
      warehouse_id: draft.warehouseId,
      production_date: draft.date,
      batch_reference: draft.batchRef.trim() || null,
      notes: draft.notes.trim() || null,
      items: draft.lines
        .filter((l) => l.productId)
        .map((l) => ({ product_id: l.productId, unit_id: l.unitId || null, quantity: decimal(l.qty, 4), unit_cost: decimal(l.unitCost, 6),
          // Only prices entered here are sent; the server fills the rest from the price lists.
          prices: mayPrice ? Object.entries(l.prices).map(([id, price]) => ({ price_list_id: id, price: Number.isFinite(price) ? decimal(price, 4) : null })) : [],
        })),
    };
    setBusy(true);
    let saved: ProductionEntry;
    try {
      saved = entry
        ? (await api.put<{ data: ProductionEntry }>(`${PATHS.productionEntries}/${entry.id}`, body)).data
        : (await api.post<{ data: ProductionEntry }>(PATHS.productionEntries, body)).data;
    } catch (err) {
      setBusy(false);
      if (err instanceof ApiError && err.code === "VALIDATION_FAILED") setErrors(mapServerErrors(err.fieldErrors, draft));
      toast.error("Production entry not saved", errorMessage(err));
      return;
    }
    setDirty(false);
    invalidate(PATHS.productionEntries);
    if (!thenPost) {
      setBusy(false);
      toast.success("Production entry saved as draft", saved.entry_number);
      onSaved(saved);
      return;
    }
    try {
      const posted = (await api.post<{ data: ProductionEntry }>(`${PATHS.productionEntries}/${saved.id}/post`)).data;
      invalidate(PATHS.productionEntries, PATHS.balances, PATHS.movements);
      toast.success("Production posted", `${posted.entry_number}: stock added to ${posted.warehouse?.name ?? "the store"}.`);
      onSaved(posted);
    } catch (err) {
      toast.error("Saved as draft but not posted", errorMessage(err));
      onSaved(saved);
    } finally {
      setBusy(false);
    }
  };

  const check = (then: () => void) => {
    setSubmitted(true);
    const e = validate(current());
    setErrors(e);
    if (Object.keys(e).length) {
      toast.error("Check the entry", "Complete the highlighted fields.");
      return;
    }
    then();
  };

  const errCount = Object.keys(errors).length;
  const exit = () => (dirty ? setConfirmLeave(true) : onExit());

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Production" }, { label: "Production Entries", href: "/production" }, { label: entry ? entry.entry_number : "New entry" }]}
        title={entry ? `Edit ${entry.entry_number}` : "New production entry"}
        description="Record finished or semi-finished goods made. Posting adds the quantities to the store at the cost entered."
        actions={
          <Button icon={ArrowLeft} variant="ghost" onClick={exit}>
            Back
          </Button>
        }
      />

      {submitted && errCount > 0 && (
        <Notice tone="danger" icon={AlertTriangle} title="Some details need attention" className="mb-4">
          {errors.lines ?? "Fix the highlighted fields below, then save or post again."}
        </Notice>
      )}

      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_340px]">
        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader title="Production details" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Receiving store" required error={errors.warehouseId}>
                {(p) => (
                  <Select {...p} value={warehouseId} onChange={(e) => set("warehouseId", e.target.value)} invalid={!!errors.warehouseId}>
                    <option value="">Select store…</option>
                    {stores.map((w) => (
                      <option key={w.id} value={w.id}>
                        {w.name}
                      </option>
                    ))}
                  </Select>
                )}
              </Field>
              <Field label="Production date" required error={errors.date}>
                {(p) => <DateInput {...p} value={productionDate} max={today ?? undefined} onChange={(e) => set("date", e.target.value)} />}
              </Field>
              <Field label="Batch reference" error={errors.batchRef} hint="Optional batch or lot number for this run">
                {(p) => <Input {...p} value={v.batchRef} maxLength={60} onChange={(e) => set("batchRef", e.target.value)} placeholder="e.g. B1205-01" />}
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader
              title="Products made"
              description={`${filledCount} product line${filledCount === 1 ? "" : "s"}`}
              actions={
                <Button size="sm" icon={Plus} onClick={() => update({ ...v, lines: [...v.lines, newLine()] })}>
                  Add line
                </Button>
              }
            />
            <div className="relative overflow-x-auto">
              <table className="w-full text-[13px]" style={{ minWidth: 720 + lists.length * 128 }}>
                <thead>
                  <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">
                    <th className="w-8 px-3 py-2">#</th>
                    <th className="px-3 py-2">Product</th>
                    <th className="w-28 px-3 py-2">Unit</th>
                    <th className="w-28 px-3 py-2 text-right">Quantity</th>
                    <th className="w-32 px-3 py-2 text-right">Unit cost</th>
                    {lists.map((list) => (
                      <th key={list.id} className="w-32 px-3 py-2 text-right">
                        {list.name} price
                      </th>
                    ))}
                    <th className="w-32 px-3 py-2 text-right">Line cost</th>
                    <th className="w-10 px-2 py-2">
                      <span className="sr-only">Remove</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {v.lines.map((l, i) => {
                    const p = products.get(l.productId);
                    const units = unitsFor(p);
                    const lineCost = l.qty > 0 && l.unitCost >= 0 ? l.qty * l.unitCost : 0;
                    return (
                      <tr key={l.key} className="border-b border-border align-top last:border-0">
                        <td className="px-3 py-3 text-fg-subtle tnum">{i + 1}</td>
                        <td className="px-3 py-2">
                          <ProductPicker
                            products={producible}
                            value={l.productId}
                            usedIds={used}
                            invalid={!!errors[`line.${i}.productId`]}
                            stockFor={balances.data ? (pp) => stock.get(pp.id) ?? 0 : undefined}
                            onChange={(pid) => {
                              const prod = products.get(pid);
                              const unit = unitsFor(prod)[0];
                              const baseCost = prod ? num(prod.standard_cost) : NaN;
                              setLine(i, {
                                productId: pid,
                                prices: {},
                                unitId: unit?.id ?? "",
                                unitCost: unit && unit.id === prod?.base_unit?.id && baseCost > 0 ? baseCost : l.unitCost,
                              });
                            }}
                          />
                          {errors[`line.${i}.productId`] && <p className="mt-1 text-[12px] text-danger">{errors[`line.${i}.productId`]}</p>}
                          {p && (
                            <p className="mt-0.5 text-[11px] text-fg-subtle">
                              {balances.data ? `On hand ${qty(stock.get(p.id) ?? 0)} ${p.base_unit?.code ?? ""} · ` : ""}
                              standard cost {amount(num(p.standard_cost))}
                            </p>
                          )}
                        </td>
                        <td className="px-3 py-2">
                          <Select aria-label={`Unit for line ${i + 1}`} value={l.unitId} disabled={units.length < 2} onChange={(e) => setLine(i, { unitId: e.target.value, prices: {} })}>
                            {units.length === 0 && <option value="">—</option>}
                            {units.map((u) => (
                              <option key={u.id} value={u.id}>
                                {u.code}
                              </option>
                            ))}
                          </Select>
                        </td>
                        <td className="px-3 py-2">
                          <NumberInput
                            aria-label={`Quantity for line ${i + 1}`}
                            value={l.qty}
                            onValueChange={(n) => setLine(i, { qty: n })}
                            invalid={!!errors[`line.${i}.qty`]}
                            step={1}
                            min={0}
                          />
                          {errors[`line.${i}.qty`] && <p className="mt-1 text-[12px] text-danger">{errors[`line.${i}.qty`]}</p>}
                        </td>
                        <td className="px-3 py-2">
                          <NumberInput
                            aria-label={`Unit cost for line ${i + 1}`}
                            value={l.unitCost}
                            onValueChange={(n) => setLine(i, { unitCost: n })}
                            invalid={!!errors[`line.${i}.unitCost`]}
                            step={0.01}
                            min={0}
                          />
                          {errors[`line.${i}.unitCost`] && <p className="mt-1 text-[12px] text-danger">{errors[`line.${i}.unitCost`]}</p>}
                        </td>
                        {lists.map((list) => {
                          const price = l.productId ? salePrice(l, list.id) : NaN;
                          return (
                            <td key={list.id} className="px-3 py-2">
                              <NumberInput
                                aria-label={`${list.name} price for line ${i + 1}`}
                                value={price}
                                onValueChange={(n) => setLine(i, { prices: { ...l.prices, [list.id]: n } })}
                                disabled={!mayPrice || !l.productId}
                                step={0.01}
                                min={0}
                              />
                              {price < l.unitCost && <p className="mt-1 text-[12px] text-danger">Below unit cost</p>}
                            </td>
                          );
                        })}
                        <td className="px-3 py-3 text-right font-medium tnum">{amount(lineCost)}</td>
                        <td className="px-2 py-2">
                          <IconButton
                            icon={Trash2}
                            label={`Remove line ${i + 1}`}
                            size="sm"
                            disabled={v.lines.length === 1}
                            onClick={() => update({ ...v, lines: v.lines.filter((_, j) => j !== i) })}
                            className="hover:text-danger"
                          />
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="border-t border-border p-3">
              <Button size="sm" variant="ghost" icon={Plus} onClick={() => update({ ...v, lines: [...v.lines, newLine()] })}>
                Add another product
              </Button>
            </div>
          </Card>

          <Card>
            <CardHeader title="Notes" />
            <CardBody>
              <Textarea
                aria-label="Production notes"
                value={v.notes}
                maxLength={1000}
                onChange={(e) => set("notes", e.target.value)}
                placeholder="Shift, yield, quality remarks…"
              />
            </CardBody>
          </Card>
        </div>

        <div className="xl:sticky xl:top-20 xl:self-start">
          <Card>
            <CardHeader title="Summary" />
            <CardBody>
              <TotalsTable rows={[{ label: "Production cost", value: total, strong: true }]} />
              <p className="mt-3 text-[12px] text-fg-subtle">
                Unit cost defaults to the product&apos;s standard cost. Materials used are not deducted yet; this entry only adds the finished goods to stock. The server
                recalculates the cost when the entry is saved.
              </p>
              <div className="mt-4 flex flex-col gap-2">
                {can("production.post") && (
                  <Button variant="primary" icon={Send} loading={busy} onClick={() => check(() => setConfirmPost(true))}>
                    Save and post entry
                  </Button>
                )}
                <Button icon={Save} loading={busy} onClick={() => check(() => void save(false))}>
                  Save as draft
                </Button>
                <Button variant="ghost" onClick={exit} disabled={busy}>
                  Cancel
                </Button>
              </div>
            </CardBody>
          </Card>
        </div>
      </div>

      <ConfirmDialog
        open={confirmPost}
        onCancel={() => setConfirmPost(false)}
        onConfirm={() => {
          setConfirmPost(false);
          void save(true);
        }}
        title="Post this production entry?"
        confirmLabel="Post entry"
        message={
          <>
            <p>
              {filledCount} line{filledCount === 1 ? "" : "s"} costing <strong className="text-fg">{money(total)}</strong> will be added to{" "}
              <strong className="text-fg">{warehouse?.name ?? "the store"}</strong> stock, and the cost is booked to inventory against work in progress.
            </p>
            <p className="mt-2">A posted production entry cannot be edited or cancelled.</p>
          </>
        }
      />
      <ConfirmDialog
        open={confirmLeave}
        onCancel={() => setConfirmLeave(false)}
        onConfirm={() => {
          setConfirmLeave(false);
          onExit();
        }}
        tone="danger"
        title="Discard unsaved changes?"
        confirmLabel="Discard changes"
        message="Your changes to this production entry have not been saved."
      />
    </>
  );
}
