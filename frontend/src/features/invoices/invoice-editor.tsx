"use client";

import { AlertTriangle, ArrowLeft, CreditCard, Plus, Save, Send, ShieldAlert, Trash2 } from "lucide-react";
import { useMemo, useState } from "react";
import { Meter } from "@/components/charts/charts";
import { TotalsTable } from "@/components/erp/document";
import { CustomerPicker } from "@/components/erp/customer-picker";
import { ProductPicker } from "@/components/erp/product-picker";
import { Badge } from "@/components/ui/badge";
import { Button, IconButton } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DateInput, Field, NumberInput, Select, Textarea } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, byId, stockIndex, useBalances, useCustomers, useProducts, useReps, useWarehouses } from "@/lib/api/resources";
import type { CreditCheck, PriceLookup, SalesInvoice } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { amount, money, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

const CREATE_KEY_STORE = "invoice-create-key";

/**
 * The idempotency key for creating this exact invoice. A retry of the same invoice (the page was
 * left or reloaded while the request ran, or the reply was lost) reuses the key, so the server
 * returns the invoice it already made instead of making a second one. Any change to the invoice
 * gets a new key, because the server refuses a key reused with different data.
 */
function createKeyFor(body: unknown): string {
  const json = JSON.stringify(body);
  const fresh = () =>
    typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
  try {
    const saved = JSON.parse(sessionStorage.getItem(CREATE_KEY_STORE) ?? "null") as { json?: string; key?: string } | null;
    if (saved?.json === json && typeof saved.key === "string") return saved.key;
    const key = fresh();
    sessionStorage.setItem(CREATE_KEY_STORE, JSON.stringify({ json, key }));
    return key;
  } catch {
    return fresh();
  }
}

/** Called once the server confirmed the invoice, so a later identical invoice is a new sale. */
function forgetCreateKey(): void {
  try {
    sessionStorage.removeItem(CREATE_KEY_STORE);
  } catch {
    /* storage unavailable: nothing was kept */
  }
}

type SaleType = "cash" | "credit";

interface Line {
  key: string;
  productId: string;
  qty: number;
  /** Manual selling price; NaN means use the price list price. */
  unitPrice: number;
  discountPct: number;
  /** Set on lines loaded from an invoice being edited, so they are saved as they were. */
  unit?: { id: string; code: string | null };
  isFree?: boolean;
  /** A flat (not percentage) line discount carried over from the invoice being edited. */
  discountAmount?: number;
}

type Condition = "sellable" | "damaged" | "expired";

/** Goods the customer hands back with this sale. */
interface ReturnLine {
  key: string;
  productId: string;
  qty: number;
  /** Credit price; NaN means the price list price. */
  unitPrice: number;
  condition: Condition;
}

interface Draft {
  date: string;
  customerId: string;
  warehouseId: string;
  repId: string;
  saleType: SaleType | "";
  notes: string;
  lines: Line[];
  returns: ReturnLine[];
  /** Why a posted invoice is being edited. */
  reason: string;
}

type Errors = Record<string, string>;

let lineSeq = 0;
const newLine = (): Line => ({ key: `l${++lineSeq}`, productId: "", qty: NaN, unitPrice: NaN, discountPct: 0 });
const newReturn = (): ReturnLine => ({ key: `r${++lineSeq}`, productId: "", qty: NaN, unitPrice: NaN, condition: "expired" });
const decimal = (n: number, places: number) => String(Number(n.toFixed(places)));

/** Quantity and unit price the server would invoice part of a line at. */
interface Tranche {
  quantity: string;
  unit_price: string | null;
}

/** Goods the entered lines earn free under the products' rules, in base units. */
interface FreeIssue {
  product_id: string;
  product_code: string;
  product_name: string;
  quantity: string;
}

/**
 * The server splits a line when it runs across batches with different prices. Joined again for
 * editing, so it is priced afresh when saved.
 */
function joinSplitLines(items: NonNullable<SalesInvoice["items"]>): NonNullable<SalesInvoice["items"]> {
  const out: NonNullable<SalesInvoice["items"]> = [];
  const priced = (i: (typeof out)[number]) => i.price_source === "batch" || i.price_source === "list";
  for (const i of items) {
    const at = out.findIndex(
      (x) => priced(x) && priced(i) && x.product_id === i.product_id && x.unit?.id === i.unit?.id && x.is_free_issue === i.is_free_issue && x.discount_percent === i.discount_percent,
    );
    if (at < 0) {
      out.push(i);
      continue;
    }
    const sum = (a: string, b: string) => String(num(a) + num(b));
    out[at] = { ...out[at], quantity: sum(out[at].quantity, i.quantity), gross_amount: sum(out[at].gross_amount, i.gross_amount), discount_amount: sum(out[at].discount_amount, i.discount_amount) };
  }
  return out;
}

/** The editor's form values for an invoice being edited. */
function draftFrom(invoice: SalesInvoice): Draft {
  // Free lines of a product's rule are not editable: the server adds them again on save.
  const items = (invoice.items ?? []).filter((i) => !i.is_scheme_free_issue);
  // An invoice-level discount is spread over the lines, so take each line's share back out.
  const invoiceDiscount = num(invoice.invoice_discount_amount);
  const chargeable = items.filter((i) => !i.is_free_issue);
  const afterDiscounts = chargeable.reduce((a, i) => a + num(i.gross_amount) - num(i.discount_amount), 0);
  const keep = afterDiscounts > 0 ? afterDiscounts / (afterDiscounts + invoiceDiscount) : 1;
  return {
    date: invoice.invoice_date,
    customerId: invoice.customer?.id ?? "",
    warehouseId: invoice.warehouse?.id ?? "",
    repId: invoice.sales_representative?.id ?? "none",
    saleType: invoice.sale_type,
    notes: invoice.notes ?? "",
    returns: [],
    reason: "",
    lines: joinSplitLines(items).map((i) => {
      const percent = num(i.discount_percent);
      const flat = Math.round((num(i.gross_amount) - (num(i.gross_amount) - num(i.discount_amount)) / keep) * 100) / 100;
      return {
        key: `l${++lineSeq}`,
        productId: i.product_id ?? "",
        qty: num(i.quantity),
        // Only a price someone chose is kept; batch and list prices are worked out again.
        unitPrice: i.is_free_issue || i.price_source === "batch" || i.price_source === "list" ? NaN : num(i.unit_price),
        discountPct: percent,
        unit: i.unit ? { id: i.unit.id, code: i.unit.code } : undefined,
        isFree: i.is_free_issue,
        discountAmount: !percent && flat > 0 ? flat : undefined,
      };
    }),
  };
}

/** Price lookups are cached per product, customer and date for the life of the page. */
const lookupCache = new Map<string, Promise<PriceLookup | null>>();
function lookupPrice(productId: string, customerId: string, date: string): Promise<PriceLookup | null> {
  const k = `${productId}:${customerId}:${date}`;
  let hit = lookupCache.get(k);
  if (!hit) {
    hit = api
      .get<{ data: PriceLookup }>("pricing/price-lookup", { product_id: productId, customer_id: customerId || undefined, date })
      .then((r) => r.data)
      .catch(() => null);
    lookupCache.set(k, hit);
  }
  return hit;
}

function validate(v: Draft): Errors {
  const e: Errors = {};
  if (!v.customerId) e.customerId = "Select the customer.";
  if (!v.warehouseId) e.warehouseId = "Select the dispatch warehouse.";
  if (!v.date) e.date = "Enter the invoice date.";
  if (!v.saleType) e.saleType = "Choose cash or credit.";
  if (!v.lines.some((l) => l.productId)) e.lines = "Add at least one product.";
  v.lines.forEach((l, i) => {
    if (!l.productId) return;
    if (!(l.qty > 0)) e[`line.${i}.qty`] = "Enter a quantity above zero.";
    if (Number.isFinite(l.unitPrice) && l.unitPrice < 0) e[`line.${i}.unitPrice`] = "Price cannot be negative.";
    if (!(l.discountPct >= 0 && l.discountPct <= 100)) e[`line.${i}.discountPct`] = "Between 0 and 100.";
  });
  v.returns.forEach((l, i) => {
    if (!l.productId) return;
    if (!(l.qty > 0)) e[`return.${i}.qty`] = "Enter a quantity above zero.";
    if (Number.isFinite(l.unitPrice) && !(l.unitPrice > 0)) e[`return.${i}.unitPrice`] = "Enter a price above zero.";
  });
  return e;
}

function mapServerErrors(fields: Record<string, string>, v: Draft): Errors {
  const filled = v.lines.map((l, i) => (l.productId ? i : -1)).filter((i) => i >= 0);
  const top: Record<string, string> = {
    customer_id: "customerId",
    warehouse_id: "warehouseId",
    branch_id: "warehouseId",
    invoice_date: "date",
    sale_type: "saleType",
    sales_representative_id: "repId",
    notes: "notes",
    items: "lines",
  };
  const item: Record<string, string> = { product_id: "productId", unit_id: "productId", quantity: "qty", unit_price: "unitPrice", discount_percent: "discountPct" };
  const out: Errors = {};
  for (const [field, message] of Object.entries(fields)) {
    if (top[field]) out[top[field]] = message;
    const m = /^items\.(\d+)\.(\w+)$/.exec(field);
    if (m) out[`line.${filled[Number(m[1])] ?? 0}.${item[m[2]] ?? "productId"}`] = message;
  }
  return out;
}

export function InvoiceEditor({ presetCustomerId, invoice, onExit, onSaved }: { presetCustomerId?: string; invoice?: SalesInvoice; onExit: () => void; onSaved: (i: SalesInvoice) => void }) {
  /** Editing a posted invoice reverses it and posts a replacement. */
  const replacing = invoice?.status === "posted";
  const toast = useToast();
  const today = useToday();
  const { can } = useSession();
  const customersQuery = useCustomers();
  const productsQuery = useProducts();
  const warehousesQuery = useWarehouses();
  const repsQuery = useReps();
  const balances = useBalances(can("inventory.view"));

  const [v, setV] = useState<Draft>(() =>
    invoice ? draftFrom(invoice) : { date: "", customerId: presetCustomerId ?? "", warehouseId: "", repId: "", saleType: "", notes: "", lines: [newLine()], returns: [], reason: "" },
  );
  const [errors, setErrors] = useState<Errors>({});
  const [submitted, setSubmitted] = useState(false);
  const [confirmPost, setConfirmPost] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [confirmLeave, setConfirmLeave] = useState(false);
  const [busy, setBusy] = useState(false);

  const customers = useMemo(() => byId(customersQuery.data), [customersQuery.data]);
  const products = useMemo(() => byId(productsQuery.data), [productsQuery.data]);
  const sellable = useMemo(() => (productsQuery.data ?? []).filter((p) => p.status === "active" && p.is_sellable), [productsQuery.data]);
  const warehouses = useMemo(() => (warehousesQuery.data ?? []).filter((w) => w.is_active && w.is_sellable_stock), [warehousesQuery.data]);

  // Defaults that depend on loaded data are derived, not copied into state, until the user changes them.
  const customer = customers.get(v.customerId);
  const creditAllowed = customer?.credit.is_credit_allowed ?? false;
  const invoiceDate = v.date || today || "";
  const warehouseId = v.warehouseId || warehouses[0]?.id || "";
  const warehouse = warehouses.find((w) => w.id === warehouseId);
  const saleType: SaleType = v.saleType || (creditAllowed ? "credit" : "cash");
  const repId = v.repId === "" ? (customer?.sales_representative?.id ?? "") : v.repId === "none" ? "" : v.repId;
  const current = (): Draft => ({ ...v, date: invoiceDate, warehouseId, saleType, repId });

  const stock = useMemo(() => {
    const index = new Map(stockIndex(balances.data, warehouseId));
    // Reversing the invoice being replaced puts its goods back before the new one takes them.
    if (replacing && warehouseId === invoice?.warehouse?.id) {
      for (const i of invoice.items ?? []) {
        if (i.product_id) index.set(i.product_id, (index.get(i.product_id) ?? 0) + num(i.quantity));
      }
    }
    return index;
  }, [balances.data, warehouseId, replacing, invoice]);
  const filled = v.lines.filter((l) => l.productId);
  const returned = v.returns.filter((l) => l.productId);
  const productIds = [...new Set([...filled, ...returned].map((l) => l.productId))].sort();

  const prices = useQuery<Map<string, PriceLookup | null>>(
    can("pricing.view") && invoiceDate && productIds.length ? `pricing/price-lookup:${v.customerId}:${invoiceDate}:${productIds.join(",")}` : null,
    async () => new Map(await Promise.all(productIds.map(async (id) => [id, await lookupPrice(id, v.customerId, invoiceDate)] as const))),
  );
  const listPriceOf = (productId: string): number | null => {
    const p = prices.data?.get(productId);
    return p?.found && p.price ? num(p.price.price) : null;
  };
  const minPriceOf = (productId: string): number | null => {
    const p = prices.data?.get(productId);
    return p?.found && p.price ? num(p.price.minimum_price) : null;
  };
  const unitOf = (l: Line) => l.unit?.id ?? products.get(l.productId)?.base_unit?.id;
  const previewLines = filled.filter((l) => l.qty > 0 && unitOf(l));
  const previewBody =
    v.customerId && warehouseId && invoiceDate && previewLines.length
      ? {
          customer_id: v.customerId,
          warehouse_id: warehouseId,
          invoice_date: invoiceDate,
          items: previewLines.map((l) => ({ product_id: l.productId, unit_id: unitOf(l), quantity: decimal(l.qty, 4), is_free_issue: !!l.isFree })),
        }
      : null;
  const preview = useQuery<{ tranches: Map<string, Tranche[]>; free: FreeIssue[] }>(
    previewBody ? `sales/invoices/price-preview:${JSON.stringify(previewBody)}` : null,
    async () => {
      const res = await api.post<{ data: { items: Tranche[][]; free_issues: FreeIssue[] } }>(`${PATHS.invoices}/price-preview`, previewBody!);
      return { tranches: new Map(previewLines.map((l, i) => [l.key, res.data.items[i] ?? []])), free: res.data.free_issues };
    },
  );
  /** Batch prices of a line, oldest stock first, unless a price was typed. */
  const tranchesOf = (l: Line): Tranche[] | null => {
    if (Number.isFinite(l.unitPrice) || l.isFree) return null;
    const parts = preview.data?.tranches.get(l.key);
    return parts?.length && parts.every((x) => x.unit_price != null) ? parts : null;
  };
  /** Effective price for a line: the manual price when entered, else the average of its batch prices. */
  const linePrice = (l: Line): number | null => {
    if (Number.isFinite(l.unitPrice)) return l.unitPrice;
    const parts = tranchesOf(l);
    if (parts) return parts.reduce((a, x) => a + num(x.quantity) * num(x.unit_price!), 0) / parts.reduce((a, x) => a + num(x.quantity), 0);
    return l.productId ? listPriceOf(l.productId) : null;
  };

  const freeIssues = preview.data?.free ?? [];
  /** Base quantity of a product leaving stock: what is billed plus what is given free. */
  const issuedOf = (productId: string) =>
    filled.reduce((sum, l) => sum + (l.productId === productId && l.qty > 0 && (!l.unit || l.unit.id === products.get(productId)?.base_unit?.id) ? l.qty : 0), 0) +
    freeIssues.reduce((sum, f) => sum + (f.product_id === productId ? num(f.quantity) : 0), 0);

  const estimate = filled.reduce(
    (acc, l) => {
      const price = linePrice(l);
      if (price == null || !(l.qty > 0)) return acc;
      const gross = price * l.qty;
      const discount = l.discountAmount ?? (gross * (l.discountPct || 0)) / 100;
      return { gross: acc.gross + gross, discount: acc.discount + discount };
    },
    { gross: 0, discount: 0 },
  );
  estimate.discount += num(invoice?.invoice_discount_amount);
  const estimatedNet = estimate.gross - estimate.discount;
  // The invoice being replaced is still in the customer's outstanding balance until it is reversed.
  const replacedCredit = replacing && invoice.sale_type === "credit" && invoice.customer?.id === v.customerId ? num(invoice.grand_total) : 0;
  const creditAmount = Math.max(0, estimatedNet - replacedCredit);
  const returnPrice = (l: ReturnLine): number | null => (Number.isFinite(l.unitPrice) ? l.unitPrice : l.productId ? listPriceOf(l.productId) : null);
  const returnValue = returned.reduce((sum, l) => sum + (l.qty > 0 ? (returnPrice(l) ?? 0) * l.qty : 0), 0);
  const netToPay = Math.max(0, estimatedNet - returnValue);
  const setReturn = (i: number, patch: Partial<ReturnLine>) => update({ ...v, returns: v.returns.map((l, j) => (j === i ? { ...l, ...patch } : l)) });
  const unpriced = filled.filter((l) => linePrice(l) == null).length;

  const credit = useQuery<CreditCheck>(
    customer && saleType === "credit" ? `commercial/credit-check:${customer.id}:${creditAmount.toFixed(2)}` : null,
    async () => (await api.get<{ data: CreditCheck }>(`commercial/customers/${customer!.id}/credit-check`, { amount: creditAmount.toFixed(2) })).data,
  );

  const update = (next: Draft) => {
    setV(next);
    setDirty(true);
    if (submitted) setErrors(validate({ ...next, date: next.date || invoiceDate, warehouseId: next.warehouseId || warehouseId, saleType: next.saleType || saleType }));
  };
  const set = <K extends keyof Draft>(k: K, val: Draft[K]) => update({ ...v, [k]: val });
  const setLine = (i: number, patch: Partial<Line>) => update({ ...v, lines: v.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)) });
  const changeCustomer = (id: string) => update({ ...v, customerId: id, repId: "", saleType: "" });

  const save = async (post: boolean) => {
    const draft = current();
    const branchId = warehouse?.branch?.id;
    if (!branchId) {
      toast.error("Invoice not saved", "The selected warehouse has no branch.");
      return;
    }
    const body = {
      branch_id: branchId,
      customer_id: draft.customerId,
      warehouse_id: draft.warehouseId,
      sale_type: draft.saleType,
      invoice_date: draft.date,
      sales_representative_id: draft.repId || null,
      ...(invoice ? { invoice_discount_amount: invoice.invoice_discount_amount, reason: draft.reason.trim() || null } : {}),
      notes: draft.notes.trim() || null,
      post,
      ...(post && returned.length
        ? {
            returns: draft.returns
              .filter((l) => l.productId)
              .map((l) => ({
                product_id: l.productId,
                unit_code: products.get(l.productId)?.base_unit?.code,
                quantity: decimal(l.qty, 4),
                ...(Number.isFinite(l.unitPrice) ? { unit_price: decimal(l.unitPrice, 4) } : {}),
                stock_condition: l.condition,
              })),
          }
        : {}),
      items: draft.lines
        .filter((l) => l.productId)
        .map((l) => ({
          product_id: l.productId,
          unit_id: l.unit?.id ?? products.get(l.productId)?.base_unit?.id,
          quantity: decimal(l.qty, 4),
          unit_price: Number.isFinite(l.unitPrice) ? decimal(l.unitPrice, 4) : null,
          discount_percent: l.discountPct ? decimal(l.discountPct, 4) : null,
          ...(l.discountAmount ? { discount_amount: decimal(l.discountAmount, 2) } : {}),
          ...(l.isFree ? { is_free_issue: true } : {}),
        })),
    };
    setBusy(true);
    try {
      const saved = invoice
        ? (await api.put<{ data: SalesInvoice }>(`${PATHS.invoices}/${invoice.id}`, body)).data
        : (await api.post<{ data: SalesInvoice }>(PATHS.invoices, body, createKeyFor(body))).data;
      if (!invoice) forgetCreateKey();
      setDirty(false);
      invalidate(PATHS.invoices, PATHS.reports, ...(post ? [PATHS.balances, PATHS.movements] : []));
      if (replacing) toast.success("Invoice replaced", `${invoice.invoice_number} reversed, ${saved.invoice_number} posted: ${money(num(saved.grand_total))}`);
      else if (post) toast.success("Invoice posted", `${saved.invoice_number}: ${money(num(saved.grand_total))}`);
      else toast.success("Invoice saved as draft", `${saved.invoice_number}: ${money(num(saved.grand_total))}`);
      onSaved(saved);
    } catch (err) {
      if (err instanceof ApiError && err.code === "VALIDATION_FAILED") setErrors(mapServerErrors(err.fieldErrors, draft));
      toast.error(post ? "Invoice not posted" : "Invoice not saved", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const check = (then: () => void) => {
    setSubmitted(true);
    const e = validate(current());
    if (replacing && !v.reason.trim()) e.reason = "Say why this invoice is being edited.";
    v.lines.forEach((l, i) => {
      const min = l.productId && !l.isFree ? minPriceOf(l.productId) : null;
      const batchPrice = preview.data?.tranches.get(l.key)?.some((x) => x.unit_price != null && num(x.unit_price) === l.unitPrice);
      if (Number.isFinite(l.unitPrice) && min != null && l.unitPrice < min && !batchPrice && !e[`line.${i}.unitPrice`]) e[`line.${i}.unitPrice`] = `Minimum price is ${amount(min)}.`;
    });
    setErrors(e);
    if (Object.keys(e).length) {
      toast.error("Check the invoice", "Complete the highlighted fields.");
      return;
    }
    then();
  };

  const exit = () => (dirty ? setConfirmLeave(true) : onExit());
  const errCount = Object.keys(errors).length;
  const activeCustomers = (customersQuery.data ?? []).filter((c) => c.status === "active" || c.id === v.customerId);
  const overLimit = saleType === "credit" && credit.data?.decision === "requires_override";
  const creditBlocked = saleType === "credit" && credit.data?.decision === "not_allowed";

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Sales" }, { label: "Sales Invoices", href: "/sales/invoices" }, { label: invoice ? `Edit ${invoice.invoice_number}` : "New invoice" }]}
        title={invoice ? `Edit ${invoice.invoice_number}` : "New sales invoice"}
        description={
          replacing
            ? "Saving reverses this invoice and posts a corrected one under a new invoice number."
            : "Prices come from the oldest batch in stock (or the price list when it has none) unless you enter a price. The server applies discount limits and taxes. Posting deducts stock."
        }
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

      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_360px]">
        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader title="Invoice details" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Customer" required error={errors.customerId} className="sm:col-span-2">
                {(p) => (
                  <CustomerPicker
                    id={p.id}
                    invalid={p["aria-invalid"]}
                    describedBy={p["aria-describedby"]}
                    customers={activeCustomers}
                    value={v.customerId}
                    onChange={changeCustomer}
                  />
                )}
              </Field>
              <Field label="Dispatch warehouse" required error={errors.warehouseId}>
                {(p) => (
                  <Select {...p} value={warehouseId} onChange={(e) => set("warehouseId", e.target.value)}>
                    <option value="">Select warehouse…</option>
                    {warehouses.map((w) => (
                      <option key={w.id} value={w.id}>
                        {w.name}
                      </option>
                    ))}
                  </Select>
                )}
              </Field>
              <Field label="Invoice date" required error={errors.date}>
                {(p) => <DateInput {...p} value={invoiceDate} max={today ?? undefined} onChange={(e) => set("date", e.target.value)} />}
              </Field>
              <Field label="Sales representative" error={errors.repId} hint="Defaults to the customer's assigned representative">
                {(p) => (
                  <Select {...p} value={repId || "none"} onChange={(e) => set("repId", e.target.value)}>
                    <option value="none">None</option>
                    {(repsQuery.data ?? [])
                      .filter((r) => r.status === "active" || r.id === repId)
                      .map((r) => (
                        <option key={r.id} value={r.id}>
                          {r.name}
                        </option>
                      ))}
                  </Select>
                )}
              </Field>
              <Field label="Sale type" required error={errors.saleType}>
                {() => (
                  <div role="radiogroup" aria-label="Sale type" className="grid h-9 grid-cols-2 rounded-lg border border-border-strong bg-surface-2 p-0.5">
                    {(["cash", "credit"] as SaleType[]).map((t) => {
                      const disabled = t === "credit" && !!customer && !creditAllowed;
                      return (
                        <button
                          key={t}
                          type="button"
                          role="radio"
                          aria-checked={saleType === t}
                          disabled={disabled}
                          title={disabled ? "This customer is not allowed credit" : undefined}
                          onClick={() => set("saleType", t)}
                          className={cn(
                            "rounded-md text-[13px] font-medium capitalize transition-colors disabled:opacity-40",
                            saleType === t ? "bg-surface text-fg shadow-sm" : "text-fg-muted hover:text-fg",
                          )}
                        >
                          {t}
                        </button>
                      );
                    })}
                  </div>
                )}
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader
              title="Items"
              description={customer ? `Price list: ${customer.price_list?.name ?? "default"}` : "Select a customer to apply their price list"}
              actions={
                <Button size="sm" icon={Plus} onClick={() => update({ ...v, lines: [...v.lines, newLine()] })}>
                  Add line
                </Button>
              }
            />
            <div className="relative overflow-x-auto">
              <table className="w-full min-w-[760px] text-[13px]">
                <thead>
                  <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">
                    <th className="w-8 px-3 py-2">#</th>
                    <th className="px-3 py-2">Product</th>
                    <th className="w-24 px-3 py-2 text-right">Qty</th>
                    <th className="w-28 px-3 py-2 text-right">Unit price</th>
                    <th className="w-24 px-3 py-2 text-right">Disc. %</th>
                    <th className="w-32 px-3 py-2 text-right">Amount</th>
                    <th className="w-10 px-2 py-2">
                      <span className="sr-only">Remove</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {v.lines.map((l, i) => {
                    const p = products.get(l.productId);
                    const listPrice = l.productId ? listPriceOf(l.productId) : null;
                    const minPrice = l.productId ? minPriceOf(l.productId) : null;
                    const price = l.isFree ? 0 : linePrice(l);
                    const parts = tranchesOf(l);
                    const batchPrices = preview.data?.tranches.get(l.key)?.map((x) => (x.unit_price == null ? null : num(x.unit_price))) ?? [];
                    const overridden = Number.isFinite(l.unitPrice);
                    const belowMin = overridden && minPrice != null && l.unitPrice < minPrice && !batchPrices.includes(l.unitPrice);
                    const priceErr = errors[`line.${i}.unitPrice`] ?? (belowMin ? `Below minimum ${amount(minPrice)}.` : undefined);
                    const lookup = prices.data?.get(l.productId);
                    const onHand = p ? (stock.get(p.id) ?? 0) : 0;
                    const short = !!p && p.is_stock_tracked && !!balances.data && l.qty > onHand;
                    const gross = price != null && l.qty > 0 ? price * l.qty : 0;
                    const lineNet = gross - (l.discountAmount ?? (gross * (l.discountPct || 0)) / 100);
                    const billable = p && !p.is_batch_tracked ? onHand + num(p.negative_stock_limit) : onHand;
                    const shortMsg = l.qty > billable ? `Only ${qty(Math.max(billable, 0))} can be billed here.` : `Stock will go ${qty(l.qty - onHand)} below zero.`;
                    const qtyErr = errors[`line.${i}.qty`] ?? (short ? shortMsg : undefined);
                    return (
                      <tr key={l.key} className="border-b border-border align-top last:border-0">
                        <td className="px-3 py-3 text-fg-subtle tnum">{i + 1}</td>
                        <td className="px-3 py-2">
                          <ProductPicker
                            products={sellable}
                            value={l.productId}
                            usedIds={new Set(v.lines.map((x) => x.productId).filter(Boolean))}
                            invalid={!!errors[`line.${i}.productId`]}
                            stockFor={balances.data ? (pp) => stock.get(pp.id) ?? 0 : undefined}
                            onChange={(pid) => setLine(i, { productId: pid, unitPrice: NaN, unit: undefined, isFree: false, discountAmount: undefined })}
                          />
                          {errors[`line.${i}.productId`] && <p className="mt-1 text-[12px] text-danger">{errors[`line.${i}.productId`]}</p>}
                          {p && balances.data && (
                            <p className="mt-0.5 text-[11px] text-fg-subtle">
                              Available {qty(onHand)} {p.base_unit?.code}
                            </p>
                          )}
                          {l.unit && l.unit.id !== p?.base_unit?.id && <p className="mt-0.5 text-[11px] text-fg-subtle">Quantity in {l.unit.code}</p>}
                          {l.isFree && <p className="mt-0.5 text-[11px] text-success">Free issue</p>}
                        </td>
                        <td className="px-3 py-2">
                          <NumberInput
                            aria-label={`Quantity for line ${i + 1}`}
                            value={l.qty}
                            onValueChange={(n) => setLine(i, { qty: n })}
                            invalid={!!qtyErr}
                            step={1}
                            min={0}
                          />
                          {qtyErr && <p className={cn("mt-1 text-[12px]", errors[`line.${i}.qty`] ? "text-danger" : "text-warning")}>{qtyErr}</p>}
                        </td>
                        <td className="px-3 py-2">
                          {l.productId && !l.isFree ? (
                            <>
                              <NumberInput
                                aria-label={`Unit price for line ${i + 1}`}
                                value={l.unitPrice}
                                placeholder={parts ? amount(num(parts[0].unit_price!)) : listPrice != null ? amount(listPrice) : "Price"}
                                onValueChange={(n) => setLine(i, { unitPrice: n })}
                                invalid={!!priceErr || (!overridden && !parts && !!lookup && !lookup.found)}
                                min={0}
                                step={0.01}
                              />
                              {priceErr ? (
                                <p className={cn("mt-1 text-[12px]", errors[`line.${i}.unitPrice`] ? "text-danger" : "text-warning")}>{priceErr}</p>
                              ) : overridden && listPrice != null && l.unitPrice !== listPrice ? (
                                <button type="button" className="mt-1 text-[11px] text-fg-subtle underline hover:text-fg" onClick={() => setLine(i, { unitPrice: NaN })}>
                                  List {amount(listPrice)} · reset
                                </button>
                              ) : parts && parts.length > 1 ? (
                                <p className="mt-1 text-right text-[11px] text-fg-subtle">
                                  {parts.map((x) => `${qty(num(x.quantity))} × ${amount(num(x.unit_price!))}`).join(" + ")}
                                </p>
                              ) : !overridden && !parts && lookup && !lookup.found ? (
                                <p className="mt-1 text-[12px] text-danger" title={lookup.explanation}>
                                  No price set, enter one
                                </p>
                              ) : null}
                            </>
                          ) : (
                            <p className="py-1.5 text-right text-fg-subtle">—</p>
                          )}
                        </td>
                        <td className="px-3 py-2">
                          <NumberInput
                            aria-label={`Discount percent for line ${i + 1}`}
                            value={l.discountPct}
                            onValueChange={(n) => setLine(i, { discountPct: Number.isFinite(n) ? n : 0, discountAmount: undefined })}
                            invalid={!!errors[`line.${i}.discountPct`]}
                            min={0}
                            max={100}
                            step={0.5}
                          />
                          {l.discountAmount != null && <p className="mt-1 text-[11px] text-fg-subtle">{amount(l.discountAmount)} off</p>}
                          {errors[`line.${i}.discountPct`] && <p className="mt-1 text-[12px] text-danger">{errors[`line.${i}.discountPct`]}</p>}
                        </td>
                        <td className="px-3 py-3 text-right font-medium tnum">{price != null ? amount(lineNet) : <span className="text-fg-subtle">—</span>}</td>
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
                  {/* Added by the server on save; shown here so the user sees what leaves stock. */}
                  {freeIssues.map((f, i) => {
                    const p = products.get(f.product_id);
                    const onHand = stock.get(f.product_id) ?? 0;
                    const issued = issuedOf(f.product_id);
                    const short = !!p && p.is_stock_tracked && !!balances.data && issued > onHand;
                    const billable = p && !p.is_batch_tracked ? onHand + num(p.negative_stock_limit) : onHand;
                    return (
                      <tr key={`free-${f.product_id}-${i}`} className="border-b border-border bg-surface-2/40 align-top last:border-0">
                        <td className="px-3 py-3 text-fg-subtle tnum">{v.lines.length + i + 1}</td>
                        <td className="px-3 py-2">
                          <p className="font-medium">{f.product_name}</p>
                          <p className="mt-0.5 text-[11px] text-fg-subtle">
                            {f.product_code}
                            {balances.data && ` · Available ${qty(onHand)} ${p?.base_unit?.code ?? ""}`}
                          </p>
                          <p className="mt-0.5 text-[11px] text-success">Free issue · from the product&apos;s rule</p>
                        </td>
                        <td className="px-3 py-3 text-right tnum">
                          {qty(num(f.quantity))}
                          {short && (
                            <p className="mt-1 text-[12px] text-warning">
                              {issued > billable ? `Only ${qty(Math.max(billable, 0))} can be billed here, ${qty(issued)} needed.` : `Stock will go ${qty(issued - onHand)} below zero.`}
                            </p>
                          )}
                        </td>
                        <td className="px-3 py-3 text-right text-fg-subtle">—</td>
                        <td className="px-3 py-3 text-right text-fg-subtle">—</td>
                        <td className="px-3 py-3 text-right font-medium tnum">{amount(0)}</td>
                        <td />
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

          {replacing && (
            <Card>
              <CardHeader title="Reason for editing" description="Kept in the audit log" />
              <CardBody>
                <Textarea aria-label="Reason for editing" value={v.reason} maxLength={400} onChange={(e) => set("reason", e.target.value)} />
                {errors.reason && <p className="mt-1 text-[12px] text-danger">{errors.reason}</p>}
              </CardBody>
            </Card>
          )}

          <Card>
            <CardHeader title="Notes" />
            <CardBody>
              <Textarea
                aria-label="Invoice notes"
                value={v.notes}
                maxLength={1000}
                onChange={(e) => set("notes", e.target.value)}
                placeholder="Delivery instructions, PO number…"
              />
            </CardBody>
          </Card>
        </div>

        <div className="space-y-4 xl:sticky xl:top-20 xl:self-start">
          {customer && (
            <Card>
              <CardHeader
                title="Customer credit"
                description={creditAllowed ? `${customer.credit.credit_days} days credit` : "Cash only"}
                actions={customer.category?.name ? <Badge>{customer.category.name}</Badge> : undefined}
              />
              <CardBody className="space-y-3">
                {!creditAllowed ? (
                  <p className="text-[13px] text-fg-muted">This customer is not allowed credit sales.</p>
                ) : saleType === "cash" ? (
                  <p className="text-[13px] text-fg-muted">Credit limit {money(num(customer.credit.credit_limit))}. Switch to credit to check the available balance.</p>
                ) : credit.data ? (
                  <>
                    <dl className="space-y-1.5 text-[13px]">
                      <div className="flex justify-between">
                        <dt className="text-fg-muted">Credit limit</dt>
                        <dd className="tnum">{money(num(credit.data.credit_limit))}</dd>
                      </div>
                      <div className="flex justify-between">
                        <dt className="text-fg-muted">Current outstanding</dt>
                        <dd className="tnum">{money(num(credit.data.outstanding_balance))}</dd>
                      </div>
                      <div className="flex justify-between">
                        <dt className="text-fg-muted">Available before invoice</dt>
                        <dd className="tnum">{money(num(credit.data.available_credit))}</dd>
                      </div>
                      <div className="flex justify-between border-t border-border pt-1.5 font-medium">
                        <dt>Exposure after this invoice</dt>
                        <dd className={cn("tnum", overLimit && "text-danger")}>{money(num(credit.data.exposure))}</dd>
                      </div>
                    </dl>
                    <Meter
                      value={num(credit.data.exposure)}
                      max={Math.max(num(credit.data.credit_limit), 1)}
                      tone={overLimit ? "danger" : num(credit.data.exposure) / Math.max(1, num(credit.data.credit_limit)) > 0.8 ? "warning" : "accent"}
                      label="Credit limit used"
                    />
                    {overLimit && (
                      <Notice tone="danger" icon={ShieldAlert} title="Credit limit exceeded">
                        {credit.data.can_override
                          ? "You can post with your credit override permission; the override is audited."
                          : "Posting will be refused. Collect payment, reduce the invoice or switch to cash."}
                      </Notice>
                    )}
                    {credit.data.warnings.map((w) => (
                      <Notice key={w.code} tone="warning" icon={CreditCard} title="Credit settings">
                        {w.message}
                      </Notice>
                    ))}
                    <p className="text-[11px] text-fg-subtle">Checked against the pre-tax estimate; the server checks the final total on posting.</p>
                  </>
                ) : credit.error ? (
                  <p className="text-[13px] text-danger">{errorMessage(credit.error)}</p>
                ) : (
                  <p className="text-[13px] text-fg-muted">Checking credit…</p>
                )}
              </CardBody>
            </Card>
          )}

          {!invoice && can("sales.returns.create") && (
            <Card>
              <CardHeader
                title="Sales return"
                description="Deducted from this invoice"
                actions={
                  <Button size="sm" icon={Plus} onClick={() => update({ ...v, returns: [...v.returns, newReturn()] })}>
                    Add return
                  </Button>
                }
              />
              {v.returns.length > 0 && (
                <CardBody className="space-y-3">
                  {v.returns.map((l, i) => {
                    const listPrice = l.productId ? listPriceOf(l.productId) : null;
                    const error = errors[`return.${i}.qty`] ?? errors[`return.${i}.unitPrice`];
                    return (
                      <div key={l.key} className="space-y-2 rounded-lg border border-border p-2">
                        <div className="flex items-start gap-2">
                          <div className="min-w-0 flex-1">
                            <ProductPicker
                              products={sellable}
                              value={l.productId}
                              usedIds={new Set(v.returns.map((x) => x.productId).filter(Boolean))}
                              onChange={(pid) => setReturn(i, { productId: pid, unitPrice: NaN })}
                            />
                          </div>
                          <IconButton icon={Trash2} label={`Remove return ${i + 1}`} size="sm" className="hover:text-danger" onClick={() => update({ ...v, returns: v.returns.filter((_, j) => j !== i) })} />
                        </div>
                        <div className="grid grid-cols-[1fr_1fr_1.2fr] gap-2">
                          <NumberInput aria-label={`Returned quantity ${i + 1}`} placeholder="Qty" value={l.qty} onValueChange={(n) => setReturn(i, { qty: n })} invalid={!!errors[`return.${i}.qty`]} min={0} step={1} />
                          <NumberInput
                            aria-label={`Credit price ${i + 1}`}
                            placeholder={listPrice != null ? amount(listPrice) : "Price"}
                            value={l.unitPrice}
                            onValueChange={(n) => setReturn(i, { unitPrice: n })}
                            invalid={!!errors[`return.${i}.unitPrice`]}
                            min={0}
                            step={0.01}
                          />
                          <Select aria-label={`Condition of return ${i + 1}`} value={l.condition} onChange={(e) => setReturn(i, { condition: e.target.value as Condition })}>
                            <option value="expired">Expired (to Returns & Damages)</option>
                            <option value="damaged">Damaged (to Returns & Damages)</option>
                            <option value="sellable">Resaleable (back to stock)</option>
                          </Select>
                        </div>
                        {error && <p className="text-[12px] text-danger">{error}</p>}
                      </div>
                    );
                  })}
                </CardBody>
              )}
            </Card>
          )}

          <Card>
            <CardHeader title="Estimate" />
            <CardBody>
              <TotalsTable
                rows={[
                  { label: "Gross", value: estimate.gross },
                  { label: "Discount", value: estimate.discount, negative: true },
                  { label: "Net before tax", value: estimatedNet, strong: !returned.length },
                  ...(returned.length
                    ? [
                        { label: "Sales return", value: returnValue, negative: true },
                        { label: "To pay before tax", value: netToPay, strong: true },
                      ]
                    : []),
                ]}
              />
              <p className="mt-3 text-[12px] text-fg-subtle">
                Tax and the final total are calculated by the server when the invoice is saved.
                {unpriced > 0 ? ` ${unpriced} line${unpriced === 1 ? " has" : "s have"} no price preview.` : ""}
              </p>
              <div className="mt-4 flex flex-col gap-2">
                {can("sales.invoices.post") && (
                  <Button variant="primary" icon={Send} loading={busy} disabled={creditBlocked} onClick={() => check(() => setConfirmPost(true))}>
                    {replacing ? "Save changes" : "Save and post invoice"}
                  </Button>
                )}
                {!replacing && <Button icon={Save} loading={busy} disabled={returned.length > 0} title={returned.length ? "A sales return is recorded only when the invoice is posted" : undefined} onClick={() => check(() => void save(false))}>
                  Save as draft
                </Button>}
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
        tone={overLimit ? "danger" : "primary"}
        title={overLimit ? "Post over the credit limit?" : replacing ? `Replace ${invoice.invoice_number}?` : "Post this invoice?"}
        confirmLabel={overLimit ? "Post with override" : replacing ? "Save changes" : "Post invoice"}
        message={
          <>
            <p>
              {saleType === "credit" ? "Credit" : "Cash"} invoice for <strong className="text-fg">{customer?.name}</strong>, about{" "}
              <strong className="text-fg">{money(estimatedNet)}</strong> before tax. Stock will be deducted from {warehouse?.name}.
              {returned.length > 0 && ` Returned goods worth about ${money(returnValue)} are deducted.`}
            </p>
            <p className="mt-2">
              {replacing
                ? `${invoice.invoice_number} will be reversed and a corrected invoice posted under a new number. Give the customer the new copy.`
                : "Once posted, only an administrator can change an invoice, by reversing and reissuing it."}
            </p>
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
        message="Your changes to this invoice have not been saved."
      />
    </>
  );
}
