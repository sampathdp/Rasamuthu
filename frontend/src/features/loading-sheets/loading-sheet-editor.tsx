"use client";

import { AlertTriangle, ArrowLeft, Plus, Save, Send, Trash2 } from "lucide-react";
import { useMemo, useState } from "react";
import { ProductPicker } from "@/components/erp/product-picker";
import { Button, IconButton } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DateInput, Field, Input, NumberInput, Select, Textarea } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, byId, stockIndex, useBalances, useProducts, useVehicles, useWarehouses } from "@/lib/api/resources";
import type { LoadingSheet, LoadingSheetType, Product, Ref } from "@/lib/api/types";
import { qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

interface Line {
  key: string;
  productId: string;
  unitId: string;
  qty: number;
}

interface Draft {
  type: LoadingSheetType;
  vehicleId: string;
  warehouseId: string;
  date: string;
  reason: string;
  notes: string;
  lines: Line[];
}

type Errors = Record<string, string>;

let lineSeq = 0;
const newLine = (): Line => ({ key: `l${++lineSeq}`, productId: "", unitId: "", qty: NaN });

const TYPE_TEXT: Record<LoadingSheetType, { title: string; other: string; hint: string }> = {
  load: { title: "Load vehicle", other: "Load from warehouse", hint: "Goods leave the main warehouse and become the vehicle's stock when the sheet is issued." },
  return: { title: "Return to warehouse", other: "Return to warehouse", hint: "Unsold goods leave the vehicle and go back into the warehouse stock." },
  damage: { title: "Damaged / expired goods", other: "Damaged stock warehouse", hint: "Goods leave the vehicle and are recorded in the damaged-stock warehouse." },
};

function unitsFor(p: Product | undefined): Ref[] {
  if (!p) return [];
  const out: Ref[] = [];
  for (const u of [p.sales_unit, p.base_unit]) if (u && !out.some((x) => x.id === u.id)) out.push(u);
  return out;
}

function validate(v: Draft): Errors {
  const e: Errors = {};
  if (!v.vehicleId) e.vehicleId = "Select the vehicle.";
  if (!v.warehouseId) e.warehouseId = "Select the warehouse.";
  if (!v.date) e.date = "Enter the date.";
  if (v.type === "damage" && !v.reason.trim()) e.reason = "Say why the goods are damaged or expired.";
  if (!v.lines.some((l) => l.productId)) e.lines = "Add at least one product.";
  v.lines.forEach((l, i) => {
    if (l.productId && !(l.qty > 0)) e[`line.${i}.qty`] = "Enter a quantity above zero.";
  });
  return e;
}

const decimal = (n: number) => String(Number(n.toFixed(4)));

export function LoadingSheetEditor({ onExit, onSaved }: { onExit: () => void; onSaved: (s: LoadingSheet) => void }) {
  const toast = useToast();
  const today = useToday();
  const { can } = useSession();
  const productsQuery = useProducts();
  const vehicles = useVehicles();
  const warehouses = useWarehouses();
  const balances = useBalances(can("inventory.view_all"));

  const [v, setV] = useState<Draft>({ type: "load", vehicleId: "", warehouseId: "", date: "", reason: "", notes: "", lines: [newLine()] });
  const [errors, setErrors] = useState<Errors>({});
  const [submitted, setSubmitted] = useState(false);
  const [confirmIssue, setConfirmIssue] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [confirmLeave, setConfirmLeave] = useState(false);
  const [busy, setBusy] = useState(false);

  const products = useMemo(() => byId(productsQuery.data), [productsQuery.data]);
  const sellable = useMemo(() => (productsQuery.data ?? []).filter((p) => p.status === "active" && p.is_stock_tracked), [productsQuery.data]);
  const date = v.date || today || "";
  const activeVehicles = useMemo(() => (vehicles.data ?? []).filter((x) => x.status === "active"), [vehicles.data]);
  const vehicle = activeVehicles.find((x) => x.id === v.vehicleId);
  const vehicleWarehouse = (warehouses.data ?? []).find((w) => w.vehicle?.id === v.vehicleId);
  const others = useMemo(
    () =>
      (warehouses.data ?? []).filter((w) => w.is_active && w.warehouse_type !== "vehicle" && (v.type === "damage" ? w.warehouse_type === "damaged" : w.warehouse_type !== "damaged")),
    [warehouses.data, v.type],
  );
  const sourceId = v.type === "load" ? v.warehouseId : (vehicleWarehouse?.id ?? "");
  const stock = useMemo(() => stockIndex(balances.data, sourceId), [balances.data, sourceId]);
  const used = new Set(v.lines.map((l) => l.productId).filter(Boolean));
  const filled = v.lines.filter((l) => l.productId).length;
  const representative = vehicle?.current_assignment?.sales_representative;
  const text = TYPE_TEXT[v.type];

  const update = (next: Draft) => {
    setV(next);
    setDirty(true);
    if (submitted) setErrors(validate({ ...next, date: next.date || date }));
  };
  const set = <K extends keyof Draft>(k: K, val: Draft[K]) => update({ ...v, [k]: val });
  const setLine = (i: number, patch: Partial<Line>) => update({ ...v, lines: v.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)) });

  const save = async (issue: boolean) => {
    const body = {
      type: v.type,
      vehicle_id: v.vehicleId,
      warehouse_id: v.warehouseId,
      transfer_date: date,
      reason: v.reason.trim() || null,
      notes: v.notes.trim() || null,
      issue,
      items: v.lines.filter((l) => l.productId).map((l) => ({ product_id: l.productId, unit_id: l.unitId, quantity: decimal(l.qty) })),
    };
    setBusy(true);
    try {
      const saved = (await api.post<{ data: LoadingSheet }>(PATHS.loadingSheets, body)).data;
      setDirty(false);
      invalidate(PATHS.loadingSheets, PATHS.stockDashboard, ...(issue ? [PATHS.balances, PATHS.movements] : []));
      toast.success(issue ? "Loading sheet issued" : "Loading sheet saved as draft", saved.sheet_number);
      onSaved(saved);
    } catch (err) {
      if (err instanceof ApiError && err.code === "VALIDATION_FAILED") setErrors(mapServerErrors(err.fieldErrors, v));
      toast.error("Loading sheet not saved", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirmIssue(false);
    }
  };

  const check = (then: () => void) => {
    setSubmitted(true);
    const e = validate({ ...v, date });
    setErrors(e);
    if (Object.keys(e).length) {
      toast.error("Check the loading sheet", "Complete the highlighted fields.");
      return;
    }
    then();
  };

  const errCount = Object.keys(errors).length;
  const exit = () => (dirty ? setConfirmLeave(true) : onExit());

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Loading Sheets", href: "/inventory/loading-sheets" }, { label: "New sheet" }]}
        title="New loading sheet"
        description="Move stock between a warehouse and a sales vehicle. Issuing the sheet moves the stock immediately."
        actions={
          <Button icon={ArrowLeft} variant="ghost" onClick={exit}>
            Back
          </Button>
        }
      />

      {submitted && errCount > 0 && (
        <Notice tone="danger" icon={AlertTriangle} title="Some details need attention" className="mb-4">
          {errors.lines ?? "Fix the highlighted fields below, then save or issue again."}
        </Notice>
      )}

      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_340px]">
        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader title="Sheet details" description={text.hint} />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Sheet type" required>
                {(p) => (
                  <Select
                    {...p}
                    value={v.type}
                    onChange={(e) => update({ ...v, type: e.target.value as LoadingSheetType, warehouseId: "", lines: v.lines.map((l) => ({ ...l })) })}
                  >
                    <option value="load">Load vehicle (warehouse → vehicle)</option>
                    <option value="return">Return stock (vehicle → warehouse)</option>
                    <option value="damage">Damaged / expired (vehicle → damaged stock)</option>
                  </Select>
                )}
              </Field>
              <Field label="Vehicle" required error={errors.vehicleId}>
                {(p) => (
                  <Select {...p} value={v.vehicleId} invalid={!!errors.vehicleId} onChange={(e) => set("vehicleId", e.target.value)}>
                    <option value="">Select vehicle…</option>
                    {activeVehicles.map((x) => (
                      <option key={x.id} value={x.id}>
                        {x.registration_number}
                        {x.current_assignment?.sales_representative?.name ? ` · ${x.current_assignment.sales_representative.name}` : " · no representative"}
                      </option>
                    ))}
                  </Select>
                )}
              </Field>
              <Field label={text.other} required error={errors.warehouseId}>
                {(p) => (
                  <Select {...p} value={v.warehouseId} invalid={!!errors.warehouseId} onChange={(e) => set("warehouseId", e.target.value)}>
                    <option value="">Select warehouse…</option>
                    {others.map((w) => (
                      <option key={w.id} value={w.id}>
                        {w.name}
                      </option>
                    ))}
                  </Select>
                )}
              </Field>
              <Field label="Date" required error={errors.date}>
                {(p) => <DateInput {...p} value={date} max={today ?? undefined} onChange={(e) => set("date", e.target.value)} />}
              </Field>
              {v.type === "damage" && (
                <Field label="Reason" required error={errors.reason} className="sm:col-span-2">
                  {(p) => <Input {...p} value={v.reason} maxLength={200} onChange={(e) => set("reason", e.target.value)} placeholder="e.g. Broken bottles, expired batch" />}
                </Field>
              )}
              {v.type === "load" && vehicle && (
                <p className="text-[12px] text-fg-muted sm:col-span-2">
                  {representative ? `Representative: ${representative.name}` : "This vehicle has no sales representative assigned. Assign one before loading it."}
                </p>
              )}
            </CardBody>
          </Card>

          <Card>
            <CardHeader
              title="Products"
              description={`${filled} product line${filled === 1 ? "" : "s"}`}
              actions={
                <Button size="sm" icon={Plus} onClick={() => update({ ...v, lines: [...v.lines, newLine()] })}>
                  Add line
                </Button>
              }
            />
            <div className="relative overflow-x-auto">
              <table className="w-full min-w-[640px] text-[13px]">
                <thead>
                  <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">
                    <th className="w-8 px-3 py-2">#</th>
                    <th className="px-3 py-2">Product</th>
                    <th className="w-28 px-3 py-2">Unit</th>
                    <th className="w-32 px-3 py-2 text-right">Quantity</th>
                    <th className="w-10 px-2 py-2">
                      <span className="sr-only">Remove</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {v.lines.map((l, i) => {
                    const p = products.get(l.productId);
                    const units = unitsFor(p);
                    const available = p ? (stock.get(p.id) ?? 0) : 0;
                    const over = !!p && !!balances.data && sourceId !== "" && l.qty > 0 && l.qty > available;
                    return (
                      <tr key={l.key} className="border-b border-border align-top last:border-0">
                        <td className="px-3 py-3 text-fg-subtle tnum">{i + 1}</td>
                        <td className="px-3 py-2">
                          <ProductPicker
                            products={sellable}
                            value={l.productId}
                            usedIds={used}
                            stockFor={balances.data && sourceId ? (pp) => stock.get(pp.id) ?? 0 : undefined}
                            onChange={(pid) => setLine(i, { productId: pid, unitId: unitsFor(products.get(pid))[0]?.id ?? "" })}
                          />
                          {p && balances.data && sourceId && (
                            <p className={over ? "mt-0.5 text-[11px] text-danger" : "mt-0.5 text-[11px] text-fg-subtle"}>
                              Available to move {qty(available)} {p.base_unit?.code ?? ""}
                              {over ? " · more than available" : ""}
                            </p>
                          )}
                        </td>
                        <td className="px-3 py-2">
                          <Select aria-label={`Unit for line ${i + 1}`} value={l.unitId} disabled={units.length < 2} onChange={(e) => setLine(i, { unitId: e.target.value })}>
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
                            invalid={!!errors[`line.${i}.qty`] || over}
                            step={1}
                            min={0}
                          />
                          {errors[`line.${i}.qty`] && <p className="mt-1 text-[12px] text-danger">{errors[`line.${i}.qty`]}</p>}
                        </td>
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
          </Card>

          <Card>
            <CardHeader title="Notes" />
            <CardBody>
              <Textarea aria-label="Loading sheet notes" value={v.notes} maxLength={1000} onChange={(e) => set("notes", e.target.value)} placeholder="Route, delivery notes, remarks…" />
            </CardBody>
          </Card>
        </div>

        <div className="xl:sticky xl:top-20 xl:self-start">
          <Card>
            <CardHeader title="Summary" />
            <CardBody>
              <dl className="space-y-2 text-[13px]">
                <div className="flex justify-between gap-3">
                  <dt className="text-fg-muted">Type</dt>
                  <dd className="font-medium">{text.title}</dd>
                </div>
                <div className="flex justify-between gap-3">
                  <dt className="text-fg-muted">Vehicle</dt>
                  <dd className="font-medium">{vehicle?.registration_number ?? "—"}</dd>
                </div>
                <div className="flex justify-between gap-3">
                  <dt className="text-fg-muted">Products</dt>
                  <dd className="font-medium tnum">{filled}</dd>
                </div>
              </dl>
              <p className="mt-3 text-[12px] text-fg-subtle">The server checks the available stock again when the sheet is issued and refuses a sheet that would take more than is there.</p>
              <div className="mt-4 flex flex-col gap-2">
                <Button variant="primary" icon={Send} loading={busy} onClick={() => check(() => setConfirmIssue(true))}>
                  Issue sheet
                </Button>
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
        open={confirmIssue}
        onCancel={() => setConfirmIssue(false)}
        onConfirm={() => void save(true)}
        title="Issue this sheet?"
        confirmLabel="Issue sheet"
        message={
          <>
            <p>
              {filled} product line{filled === 1 ? "" : "s"} will move {v.type === "load" ? "to" : "from"} <strong className="text-fg">{vehicle?.registration_number ?? "the vehicle"}</strong> now.
            </p>
            <p className="mt-2">An issued sheet cannot be edited or cancelled.</p>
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
        message="Your changes to this sheet have not been saved."
      />
    </>
  );
}

/** Maps server field names (items.2.quantity) onto the form's names (line.2.qty). */
function mapServerErrors(fields: Record<string, string>, v: Draft): Errors {
  const filledIdx = v.lines.map((l, i) => (l.productId ? i : -1)).filter((i) => i >= 0);
  const out: Errors = {};
  const top: Record<string, string> = { vehicle_id: "vehicleId", warehouse_id: "warehouseId", transfer_date: "date", reason: "reason", items: "lines" };
  for (const [field, message] of Object.entries(fields)) {
    if (top[field]) out[top[field]] = message;
    const m = /^items\.(\d+)\.(\w+)$/.exec(field);
    if (m) out[`line.${filledIdx[Number(m[1])] ?? 0}.${m[2] === "quantity" ? "qty" : "productId"}`] = message;
  }
  return out;
}
