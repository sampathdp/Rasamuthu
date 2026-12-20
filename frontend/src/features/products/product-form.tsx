"use client";

import { Coins, Package, Save } from "lucide-react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Field, FormActions, FormSection, Input, Select, Textarea, Toggle } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useBranches, useCategories, useCurrentPrices, usePriceLists, useTaxCategories, useUnits } from "@/lib/api/resources";
import type { Product, ProductType } from "@/lib/api/types";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

export const PRODUCT_TYPES: { value: ProductType; label: string }[] = [
  { value: "finished_good", label: "Finished good" },
  { value: "raw_material", label: "Raw material" },
  { value: "packaging_material", label: "Packaging material" },
  { value: "semi_finished", label: "Semi-finished" },
  { value: "trading_good", label: "Trading good" },
  { value: "consumable", label: "Consumable" },
  { value: "service", label: "Service" },
];

/** Types bought from suppliers on a GRN. Everything else is made in-house (or is a service). */
export const RECEIVABLE_PRODUCT_TYPES: ProductType[] = ["raw_material", "packaging_material"];

type ProductFlags = Pick<FormValues, "is_sellable" | "is_purchasable" | "is_manufactured">;

/** Flag defaults for a product type. Materials are bought, not sold; made goods are manufactured, not bought. */
function flagDefaults(type: ProductType): ProductFlags {
  if (RECEIVABLE_PRODUCT_TYPES.includes(type)) return { is_sellable: false, is_purchasable: true, is_manufactured: false };
  if (type === "finished_good") return { is_sellable: true, is_purchasable: false, is_manufactured: true };
  if (type === "semi_finished") return { is_sellable: false, is_purchasable: false, is_manufactured: true };
  if (type === "trading_good") return { is_sellable: true, is_purchasable: false, is_manufactured: false };
  return { is_sellable: false, is_purchasable: false, is_manufactured: false };
}

interface FormValues {
  code: string;
  name: string;
  barcode: string;
  branch_id: string;
  category_id: string;
  product_type: ProductType;
  base_unit_id: string;
  tax_category_id: string;
  standard_cost: string;
  reorder_level: string;
  reorder_quantity: string;
  is_sellable: boolean;
  is_purchasable: boolean;
  is_manufactured: boolean;
  is_stock_tracked: boolean;
  description: string;
  selling_price: string;
  /** Start date of a changed price; empty means today. */
  price_from: string;
}

function toValues(p: Product | null): FormValues {
  const type: ProductType = p?.product_type ?? "finished_good";
  const defaults = flagDefaults(type);
  return {
    code: p?.code ?? "",
    name: p?.name ?? "",
    barcode: p?.barcode ?? "",
    branch_id: p?.branch?.id ?? "",
    category_id: p?.category?.id ?? "",
    product_type: type,
    base_unit_id: p?.base_unit?.id ?? "",
    tax_category_id: p?.tax_category?.id ?? "",
    standard_cost: p ? String(Number(p.standard_cost)) : "",
    reorder_level: p ? String(Number(p.reorder_level)) : "0",
    reorder_quantity: p ? String(Number(p.reorder_quantity)) : "0",
    is_sellable: p?.is_sellable ?? defaults.is_sellable,
    is_purchasable: p?.is_purchasable ?? defaults.is_purchasable,
    is_manufactured: p?.is_manufactured ?? defaults.is_manufactured,
    is_stock_tracked: p?.is_stock_tracked ?? true,
    description: p?.description ?? "",
    selling_price: "",
    price_from: "",
  };
}

export function ProductFormDialog({
  open,
  product,
  onClose,
  onSaved,
}: {
  open: boolean;
  product: Product | null;
  onClose: () => void;
  onSaved?: (p: Product) => void;
}) {
  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={product ? "Edit product" : "Add product"}
      description={product ? `${product.code} · ${product.name}` : "Create a product in the ERP item master."}
    >
      {open && <ProductForm key={product?.id ?? "new"} product={product} onClose={onClose} onSaved={onSaved} />}
    </Dialog>
  );
}

function ProductForm({ product, onClose, onSaved }: { product: Product | null; onClose: () => void; onSaved?: (p: Product) => void }) {
  const toast = useToast();
  const { can } = useSession();
  const today = useToday();
  const branches = useBranches();
  const categories = useCategories();
  const units = useUnits();
  const taxCategories = useTaxCategories();
  const priceLists = usePriceLists();
  const [v, setV] = useState<FormValues>(() => toValues(product));
  const [errors, setErrors] = useState<Partial<Record<keyof FormValues, string>>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const defaultList = priceLists.data?.find((l) => l.is_default && l.is_active);
  const chooseBranch = (branches.data?.filter((b) => b.is_active).length ?? 0) > 1;
  const canPrice = can("pricing.manage") && Boolean(defaultList);
  const prices = useCurrentPrices(today, defaultList?.id, canPrice && Boolean(product));
  const current = prices.data?.find((p) => p.product?.id === product?.id && p.unit?.id === v.base_unit_id);
  // When editing, wait for the current price so a change keeps its minimum price.
  const priceReady = !product || prices.data !== undefined;

  const set = <K extends keyof FormValues>(key: K, value: FormValues[K]) => {
    setV((prev) => ({ ...prev, [key]: value }));
    if (errors[key]) setErrors((prev) => ({ ...prev, [key]: undefined }));
  };

  const validate = (): boolean => {
    const e: Partial<Record<keyof FormValues, string>> = {};
    if (!v.code.trim()) e.code = "Enter a product code.";
    else if (!/^[A-Za-z0-9][A-Za-z0-9._/-]*$/.test(v.code.trim())) e.code = "Use letters, numbers and . _ / - only.";
    if (!v.name.trim()) e.name = "Enter the product name.";
    if (chooseBranch && !product && !v.branch_id) e.branch_id = "Select the branch.";
    if (!v.category_id) e.category_id = "Select a category.";
    if (!v.base_unit_id) e.base_unit_id = "Select the base unit.";
    for (const key of ["standard_cost", "reorder_level", "reorder_quantity"] as const) {
      if (v[key] !== "" && !(Number(v[key]) >= 0)) e[key] = "Enter 0 or more.";
    }
    if (canPrice && v.selling_price !== "") {
      if (v.price_from && today && v.price_from < today) e.price_from = "Choose today or a later date.";
      if (!(Number(v.selling_price) >= 0)) e.selling_price = "Enter 0 or more.";
      else if (v.standard_cost !== "" && Number(v.selling_price) < Number(v.standard_cost)) e.selling_price = "The selling price is below the standard cost.";
    }
    setErrors(e);
    return Object.keys(e).length === 0;
  };

  const submit = async () => {
    setFormError(null);
    if (!validate()) return;
    setSaving(true);
    const body = {
      code: v.code.trim(),
      name: v.name.trim(),
      barcode: v.barcode.trim() || null,
      ...(v.branch_id ? { branch_id: v.branch_id } : {}),
      category_id: v.category_id,
      product_type: v.product_type,
      base_unit_id: v.base_unit_id,
      tax_category_id: v.tax_category_id || null,
      standard_cost: v.standard_cost === "" ? "0" : Number(v.standard_cost).toFixed(2),
      reorder_level: Number(v.reorder_level || 0).toFixed(2),
      reorder_quantity: Number(v.reorder_quantity || 0).toFixed(2),
      is_sellable: v.is_sellable,
      is_purchasable: v.is_purchasable,
      is_manufactured: v.is_manufactured,
      is_stock_tracked: v.product_type === "service" ? false : v.is_stock_tracked,
      description: v.description.trim() || null,
      ...(product ? {} : { units: [{ unit_id: v.base_unit_id, factor_to_base: "1", is_sales_unit: true, is_purchase_unit: true }] }),
    };
    try {
      const saved = product
        ? (await api.patch<{ data: Product }>(`${PATHS.products}/${product.id}`, body)).data
        : (await api.post<{ data: Product }>(PATHS.products, body)).data;

      if (canPrice && defaultList && today && v.selling_price !== "") {
        try {
          const price = Number(v.selling_price).toFixed(2);
          const from = v.price_from || today;
          if (current && current.effective_from === from) {
            // A price that already starts on this date is corrected, not versioned.
            await api.patch(`pricing/prices/${current.id}`, { price });
          } else {
            await api.post("pricing/prices", {
              price_list_id: defaultList.id,
              product_id: saved.id,
              unit_id: v.base_unit_id,
              price,
              effective_from: from,
              ...(current ? { minimum_price: current.minimum_price, supersede: true } : {}),
            });
          }
          invalidate("pricing/prices");
        } catch (err) {
          toast.warning("Product saved, price not saved", errorMessage(err));
        }
      }

      invalidate(PATHS.products);
      toast.success(product ? "Product updated" : "Product created", `${saved.code} · ${saved.name}`);
      onSaved?.(saved);
      onClose();
    } catch (err) {
      if (err instanceof ApiError && err.code === "VALIDATION_FAILED") {
        const mapped: Partial<Record<keyof FormValues, string>> = {};
        for (const [key, message] of Object.entries(err.fieldErrors)) {
          if (key.startsWith("units.")) mapped.base_unit_id ??= message;
          else mapped[key as keyof FormValues] ??= message;
        }
        setErrors(mapped);
        setFormError("Some fields need attention.");
      } else {
        setFormError(errorMessage(err));
      }
    } finally {
      setSaving(false);
    }
  };

  return (
    <form
      noValidate
      onSubmit={(e) => {
        e.preventDefault();
        void submit();
      }}
      className="space-y-6"
    >
      {formError && <Notice tone="danger">{formError}</Notice>}

      <FormSection title="Identification" description="Code, naming and how the item is classified." icon={Package} columns={3}>
        <Field label="Product code" required error={errors.code}>
          {(p) => <Input {...p} value={v.code} onChange={(e) => set("code", e.target.value)} maxLength={40} autoFocus={!product} />}
        </Field>
        <Field label="Product name" required error={errors.name} span={2}>
          {(p) => <Input {...p} value={v.name} onChange={(e) => set("name", e.target.value)} maxLength={200} />}
        </Field>
        {chooseBranch && (
          <Field label="Branch" required={!product} error={errors.branch_id} hint={product ? "Cannot change once stock exists." : undefined}>
            {(p) => (
              <Select {...p} value={v.branch_id} onChange={(e) => set("branch_id", e.target.value)}>
                <option value="">{product ? "Shared by all branches" : "Select branch…"}</option>
                {branches.data?.filter((b) => b.is_active || b.id === v.branch_id).map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
        )}
        <Field label="Category" required error={errors.category_id}>
          {(p) => (
            <Select {...p} value={v.category_id} onChange={(e) => set("category_id", e.target.value)}>
              <option value="">Select category…</option>
              {categories.data?.filter((c) => c.is_active || c.id === v.category_id).map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Product type" required error={errors.product_type}>
          {(p) => (
            <Select {...p} value={v.product_type} onChange={(e) => {
                const type = e.target.value as ProductType;
                setV((prev) => ({ ...prev, product_type: type, ...(product ? {} : flagDefaults(type)) }));
              }}
            >
              {PRODUCT_TYPES.map((t) => (
                <option key={t.value} value={t.value}>
                  {t.label}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Barcode" error={errors.barcode}>
          {(p) => <Input {...p} value={v.barcode} onChange={(e) => set("barcode", e.target.value)} maxLength={60} />}
        </Field>
        <Field label="Base unit" required error={errors.base_unit_id} hint={product ? "The base unit cannot change once stock exists." : undefined}>
          {(p) => (
            <Select {...p} value={v.base_unit_id} onChange={(e) => set("base_unit_id", e.target.value)}>
              <option value="">Select unit…</option>
              {units.data?.filter((u) => u.is_active || u.id === v.base_unit_id).map((u) => (
                <option key={u.id} value={u.id}>
                  {u.name} ({u.code})
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Tax category" error={errors.tax_category_id} hint="Rates come from the approved tax configuration.">
          {(p) => (
            <Select {...p} value={v.tax_category_id} onChange={(e) => set("tax_category_id", e.target.value)}>
              <option value="">Default</option>
              {taxCategories.data?.filter((t) => t.is_active || t.id === v.tax_category_id).map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Description" error={errors.description} span="full">
          {(p) => <Textarea {...p} rows={3} value={v.description} onChange={(e) => set("description", e.target.value)} maxLength={2000} />}
        </Field>
      </FormSection>

      <FormSection title="Costing and stock" description="Costs, reorder points and where the item can be used." icon={Coins} columns={3}>
        <Field label="Standard cost (LKR)" error={errors.standard_cost}>
          {(p) => <Input {...p} type="number" min={0} step="0.01" inputMode="decimal" value={v.standard_cost} onChange={(e) => set("standard_cost", e.target.value)} />}
        </Field>
        <Field label="Reorder level" error={errors.reorder_level}>
          {(p) => <Input {...p} type="number" min={0} step="any" inputMode="decimal" value={v.reorder_level} onChange={(e) => set("reorder_level", e.target.value)} />}
        </Field>
        <Field label="Reorder quantity" error={errors.reorder_quantity}>
          {(p) => <Input {...p} type="number" min={0} step="any" inputMode="decimal" value={v.reorder_quantity} onChange={(e) => set("reorder_quantity", e.target.value)} />}
        </Field>
        {canPrice && (
          <Field
            label={`${product ? "New selling price" : "Selling price"} (${defaultList?.name ?? "default list"})`}
            error={errors.selling_price}
            hint={!product ? "Optional. Effective from today." : !priceReady ? "Loading current price…" : current ? `Current: ${Number(current.price).toFixed(2)}. Leave empty to keep it.` : "Not priced yet."}
          >
            {(p) => <Input {...p} type="number" min={0} step="0.01" inputMode="decimal" disabled={!priceReady} value={v.selling_price} onChange={(e) => set("selling_price", e.target.value)} />}
          </Field>
        )}
        {canPrice && product && (
          <Field label="Price effective from" error={errors.price_from} hint="Empty means today.">
            {(p) => <Input {...p} type="date" min={today ?? undefined} value={v.price_from} onChange={(e) => set("price_from", e.target.value)} />}
          </Field>
        )}
        <div className="col-span-full grid grid-cols-1 gap-3 @xl:grid-cols-3">
          <Toggle checked={v.is_sellable} onChange={(c) => set("is_sellable", c)} label="Sellable" description="Can appear on invoices." />
          <Toggle checked={v.is_purchasable} onChange={(c) => set("is_purchasable", c)} label="Purchasable" description="Bought from suppliers on GRNs (raw and packaging materials)." />
          <Toggle
            checked={v.product_type !== "service" && v.is_stock_tracked}
            onChange={(c) => set("is_stock_tracked", c)}
            label="Stock tracked"
            description="Keeps quantities per warehouse."
            disabled={v.product_type === "service"}
          />
        </div>
      </FormSection>

      <FormActions>
        <Button onClick={onClose} disabled={saving}>
          Cancel
        </Button>
        <Button type="submit" variant="primary" icon={Save} loading={saving}>
          {product ? "Save changes" : "Create product"}
        </Button>
      </FormActions>
    </form>
  );
}
