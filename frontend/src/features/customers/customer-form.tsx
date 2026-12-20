"use client";

import { Contact, CreditCard, Save, StickyNote, UserRound, Wallet } from "lucide-react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Field, FormActions, FormSection, Input, Select, Textarea, Toggle } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, useBranches, useCustomerCategories, usePaymentTerms, usePriceLists, useReps, useSalesRoutes } from "@/lib/api/resources";
import type { Customer, CustomerTransactions } from "@/lib/api/types";
import { useSession } from "@/lib/session";

interface FormValues {
  code: string;
  name: string;
  business_name: string;
  branch_id: string;
  category_id: string;
  sales_route_id: string;
  sales_representative_id: string;
  price_list_id: string;
  contact_name: string;
  phone: string;
  email: string;
  line1: string;
  city: string;
  notes: string;
  is_credit_allowed: boolean;
  credit_limit: string;
  credit_days: string;
  payment_term_id: string;
  opening_amount: string;
  opening_type: "debit" | "credit";
}

function toValues(c: Customer | null): FormValues {
  const contact = c?.contacts?.find((x) => x.is_primary) ?? c?.contacts?.[0];
  const address = c?.addresses?.find((x) => x.is_default) ?? c?.addresses?.[0];
  return {
    code: c?.code ?? "",
    name: c?.name ?? "",
    business_name: c?.business_name ?? "",
    branch_id: c?.branch?.id ?? "",
    category_id: c?.category?.id ?? "",
    sales_route_id: c?.sales_route?.id ?? "",
    sales_representative_id: c?.sales_representative?.id ?? "",
    price_list_id: c?.price_list?.id ?? "",
    contact_name: contact?.name ?? "",
    phone: c?.phone ?? "",
    email: c?.email ?? "",
    line1: address?.line1 ?? "",
    city: address?.city ?? "",
    notes: c?.notes ?? "",
    is_credit_allowed: c?.credit.is_credit_allowed ?? false,
    credit_limit: c ? String(Number(c.credit.credit_limit)) : "0",
    credit_days: c ? String(c.credit.credit_days) : "0",
    payment_term_id: c?.credit.payment_term?.id ?? "",
    opening_amount: "",
    opening_type: "debit",
  };
}

/** Maps API field names (including nested contact and address rows) to form fields. */
function mapServerErrors(errors: Record<string, string>): Partial<Record<keyof FormValues, string>> {
  const out: Partial<Record<keyof FormValues, string>> = {};
  for (const [key, message] of Object.entries(errors)) {
    if (key.startsWith("contacts.")) out.contact_name ??= message;
    else if (key.startsWith("addresses.")) out[key.endsWith("city") ? "city" : "line1"] ??= message;
    else out[key as keyof FormValues] ??= message;
  }
  return out;
}

export function CustomerFormDialog({
  open,
  customer,
  onClose,
  onSaved,
}: {
  open: boolean;
  customer: Customer | null;
  onClose: () => void;
  onSaved?: (c: Customer) => void;
}) {
  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={customer ? "Edit customer" : "Add customer"}
      description={customer ? `${customer.code} · ${customer.name}` : "Create a customer account in the ERP."}
    >
      {open && <CustomerForm key={customer?.id ?? "new"} customer={customer} onClose={onClose} onSaved={onSaved} />}
    </Dialog>
  );
}

function CustomerForm({ customer, onClose, onSaved }: { customer: Customer | null; onClose: () => void; onSaved?: (c: Customer) => void }) {
  const toast = useToast();
  const { can } = useSession();
  const branches = useBranches();
  const categories = useCustomerCategories();
  const reps = useReps();
  const priceLists = usePriceLists();
  const routes = useSalesRoutes();
  const terms = usePaymentTerms();
  const [v, setV] = useState<FormValues>(() => toValues(customer));
  const [errors, setErrors] = useState<Partial<Record<keyof FormValues, string>>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  // Set once a new customer exists, so saving again after a later step failed does not add it twice.
  const [createdId, setCreatedId] = useState<string | null>(null);
  const existingId = customer?.id ?? createdId;

  const canCredit = can("master_data.customers.manage_credit");
  const canOpening = can("master_data.customers.manage_opening_balance");
  const transactions = useQuery(canOpening && customer ? `${PATHS.customers}:${customer.id}:transactions` : null, async () =>
    (await api.get<{ data: CustomerTransactions }>(`${PATHS.customers}/${customer!.id}/transactions`)).data,
  );
  const opening = transactions.data?.opening_balance;
  // On edit the field stays hidden until the server has said there is no opening balance yet, or that it may be corrected.
  const openingOpen = canOpening && (!customer || opening === null || opening?.editable === true);
  // Fill in the existing balance once, so a later refresh does not overwrite what is being typed.
  const [openingFilled, setOpeningFilled] = useState(false);
  if (opening?.editable && !openingFilled) {
    setOpeningFilled(true);
    setV((prev) => ({ ...prev, opening_amount: Math.abs(Number(opening.amount)).toFixed(2), opening_type: Number(opening.amount) < 0 ? "credit" : "debit" }));
  }
  const set = <K extends keyof FormValues>(key: K, value: FormValues[K]) => {
    setV((prev) => ({ ...prev, [key]: value }));
    if (errors[key]) setErrors((prev) => ({ ...prev, [key]: undefined }));
  };

  const validate = (): boolean => {
    const e: Partial<Record<keyof FormValues, string>> = {};
    if (!v.name.trim()) e.name = "Enter the customer name.";
    if (!v.branch_id) e.branch_id = "Select a branch.";
    if (v.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.email)) e.email = "Enter a valid e-mail address.";
    if (v.is_credit_allowed) {
      if (!(Number(v.credit_limit) >= 0) || v.credit_limit === "") e.credit_limit = "Enter a credit limit (0 or more).";
      if (!Number.isInteger(Number(v.credit_days)) || Number(v.credit_days) < 0) e.credit_days = "Enter whole days (0 or more).";
    }
    if (openingOpen && v.opening_amount && !(Number(v.opening_amount) >= 0)) e.opening_amount = "Enter the amount without a minus sign.";
    setErrors(e);
    return Object.keys(e).length === 0;
  };

  const submit = async () => {
    setFormError(null);
    if (!validate()) return;
    setSaving(true);
    const body = {
      name: v.name.trim(),
      business_name: v.business_name.trim() || null,
      branch_id: v.branch_id,
      category_id: v.category_id || null,
      sales_route_id: v.sales_route_id || null,
      sales_representative_id: v.sales_representative_id || null,
      price_list_id: v.price_list_id || null,
      phone: v.phone.trim() || null,
      email: v.email.trim() || null,
      notes: v.notes.trim() || null,
      contacts: v.contact_name.trim() ? [{ name: v.contact_name.trim(), phone: v.phone.trim() || null, is_primary: true }] : [],
      addresses: v.line1.trim() ? [{ address_type: "billing", line1: v.line1.trim(), city: v.city.trim() || null, is_default: true }] : [],
    };
    try {
      let saved = existingId
        ? (await api.patch<{ data: Customer }>(`${PATHS.customers}/${existingId}`, body)).data
        : (await api.post<{ data: Customer }>(PATHS.customers, body)).data;
      if (!customer) setCreatedId(saved.id);

      const creditChanged =
        !customer ||
        customer.credit.is_credit_allowed !== v.is_credit_allowed ||
        Number(customer.credit.credit_limit) !== Number(v.credit_limit) ||
        customer.credit.credit_days !== Number(v.credit_days) ||
        (customer.credit.payment_term?.id ?? "") !== v.payment_term_id;
      if (canCredit && creditChanged && (customer || v.is_credit_allowed || v.payment_term_id)) {
        saved = (
          await api.put<{ data: Customer }>(`${PATHS.customers}/${saved.id}/credit`, {
            is_credit_allowed: v.is_credit_allowed,
            credit_limit: v.is_credit_allowed ? Number(v.credit_limit).toFixed(2) : null,
            credit_days: v.is_credit_allowed ? Number(v.credit_days) : null,
            ...(v.payment_term_id ? { payment_term_id: v.payment_term_id } : {}),
          })
        ).data;
      }

      // Last, because it may be possible to post it only once. Zero is sent only to cancel an existing balance.
      const openingValue = (v.opening_type === "credit" ? -1 : 1) * Number(v.opening_amount);
      if (openingOpen && v.opening_amount !== "" && openingValue !== Number(opening?.amount ?? 0)) {
        await api.post(`${PATHS.customers}/${saved.id}/opening-balance`, { amount: (openingValue || 0).toFixed(2) });
      }

      invalidate(PATHS.customers, PATHS.routes, PATHS.routeCustomers);
      toast.success(customer ? "Customer updated" : "Customer created", `${saved.code} · ${saved.name}`);
      onSaved?.(saved);
      onClose();
    } catch (err) {
      if (err instanceof ApiError && err.code === "VALIDATION_FAILED") {
        setErrors(mapServerErrors(err.fieldErrors));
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

      <FormSection title="Account" description="How the customer is identified and who looks after them." icon={UserRound} columns={3}>
        <Field label="Customer code" hint={customer ? "Assigned by the ERP." : "Assigned by the ERP when you save (CUS-00001…)."}>
          {(p) => <Input {...p} value={customer ? v.code : ""} readOnly disabled className="font-mono" placeholder="Auto" />}
        </Field>
        <Field label="Customer name" required error={errors.name} span={2}>
          {(p) => <Input {...p} value={v.name} onChange={(e) => set("name", e.target.value)} maxLength={200} autoFocus={!customer} />}
        </Field>
        <Field label="Business name" error={errors.business_name} span={2}>
          {(p) => <Input {...p} value={v.business_name} onChange={(e) => set("business_name", e.target.value)} maxLength={200} />}
        </Field>
        <Field label="Branch" required error={errors.branch_id}>
          {(p) => (
            <Select {...p} value={v.branch_id} onChange={(e) => set("branch_id", e.target.value)}>
              <option value="">Select branch…</option>
              {branches.data?.filter((b) => b.is_active || b.id === v.branch_id).map((b) => (
                <option key={b.id} value={b.id}>
                  {b.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Category" error={errors.category_id}>
          {(p) => (
            <Select {...p} value={v.category_id} onChange={(e) => set("category_id", e.target.value)}>
              <option value="">None</option>
              {categories.data?.filter((c) => c.is_active || c.id === v.category_id).map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Route" error={errors.sales_route_id} hint="Added at the end of the route's visit order.">
          {(p) => (
            <Select {...p} value={v.sales_route_id} onChange={(e) => set("sales_route_id", e.target.value)}>
              <option value="">Not assigned</option>
              {routes.data?.filter((r) => r.is_active || r.id === v.sales_route_id).map((r) => (
                <option key={r.id} value={r.id}>
                  {r.code} · {r.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Sales representative" error={errors.sales_representative_id}>
          {(p) => (
            <Select {...p} value={v.sales_representative_id} onChange={(e) => set("sales_representative_id", e.target.value)}>
              <option value="">Not assigned</option>
              {reps.data?.filter((r) => r.status === "active" || r.id === v.sales_representative_id).map((r) => (
                <option key={r.id} value={r.id}>
                  {r.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Price list" error={errors.price_list_id} hint="Leave empty to use the default list.">
          {(p) => (
            <Select {...p} value={v.price_list_id} onChange={(e) => set("price_list_id", e.target.value)}>
              <option value="">Default</option>
              {priceLists.data?.filter((l) => l.is_active || l.id === v.price_list_id).map((l) => (
                <option key={l.id} value={l.id}>
                  {l.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
      </FormSection>

      <FormSection title="Contact" description="Primary contact and billing address." icon={Contact}>
        <Field label="Contact person" error={errors.contact_name}>
          {(p) => <Input {...p} value={v.contact_name} onChange={(e) => set("contact_name", e.target.value)} maxLength={150} />}
        </Field>
        <Field label="Phone" error={errors.phone}>
          {(p) => <Input {...p} type="tel" inputMode="tel" value={v.phone} onChange={(e) => set("phone", e.target.value)} maxLength={30} />}
        </Field>
        <Field label="E-mail" error={errors.email}>
          {(p) => <Input {...p} type="email" value={v.email} onChange={(e) => set("email", e.target.value)} maxLength={150} />}
        </Field>
        <Field label="City" error={errors.city}>
          {(p) => <Input {...p} value={v.city} onChange={(e) => set("city", e.target.value)} maxLength={100} />}
        </Field>
        <Field label="Address" error={errors.line1} span="full">
          {(p) => <Input {...p} value={v.line1} onChange={(e) => set("line1", e.target.value)} maxLength={200} />}
        </Field>
      </FormSection>

      <FormSection
        title="Credit terms"
        description={canCredit ? "Credit sales are checked against these terms when an invoice is posted." : "You need the credit management permission to change credit terms."}
        icon={CreditCard}
        columns={3}
      >
        <Toggle
          className="col-span-full"
          checked={v.is_credit_allowed}
          onChange={(checked) => set("is_credit_allowed", checked)}
          label="Allow credit sales"
          description="When off, the customer can only buy for cash."
          disabled={!canCredit}
        />
        {v.is_credit_allowed && (
          <>
            <Field label="Credit limit (LKR)" required error={errors.credit_limit}>
              {(p) => (
                <Input {...p} type="number" min={0} step="0.01" inputMode="decimal" value={v.credit_limit} onChange={(e) => set("credit_limit", e.target.value)} disabled={!canCredit} />
              )}
            </Field>
            <Field label="Credit days" required error={errors.credit_days}>
              {(p) => (
                <Input {...p} type="number" min={0} step="1" inputMode="numeric" value={v.credit_days} onChange={(e) => set("credit_days", e.target.value)} disabled={!canCredit} />
              )}
            </Field>
            <Field label="Payment term" error={errors.payment_term_id}>
              {(p) => (
                <Select {...p} value={v.payment_term_id} onChange={(e) => set("payment_term_id", e.target.value)} disabled={!canCredit}>
                  <option value="">None</option>
                  {terms.data?.filter((t) => t.is_active || t.id === v.payment_term_id).map((t) => (
                    <option key={t.id} value={t.id}>
                      {t.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
          </>
        )}
      </FormSection>

      {canOpening && (openingOpen || opening) && (
        <FormSection title="Opening balance" description="Balance brought from the old system." icon={Wallet}>
          {opening && !opening.editable ? (
            <p className="col-span-full text-sm">
              LKR {Math.abs(Number(opening.amount)).toFixed(2)} {Number(opening.amount) < 0 ? "owed to the customer" : "owed by the customer"} · {opening.date} ·{" "}
              {opening.document_number}
            </p>
          ) : (
            <>
              <Field label="Amount (LKR)" error={errors.opening_amount} hint={opening ? "Enter 0 to cancel the balance." : "Leave empty if there is none."}>
                {(p) => (
                  <Input {...p} type="number" min={0} step="0.01" inputMode="decimal" value={v.opening_amount} onChange={(e) => set("opening_amount", e.target.value)} />
                )}
              </Field>
              <Field label="Balance type">
                {(p) => (
                  <Select {...p} value={v.opening_type} onChange={(e) => set("opening_type", e.target.value as FormValues["opening_type"])}>
                    <option value="debit">Customer owes us</option>
                    <option value="credit">We owe the customer</option>
                  </Select>
                )}
              </Field>
            </>
          )}
        </FormSection>
      )}

      <FormSection title="Notes" icon={StickyNote} columns={1}>
        <Field label="Notes" error={errors.notes}>
          {(p) => <Textarea {...p} rows={3} value={v.notes} onChange={(e) => set("notes", e.target.value)} maxLength={2000} />}
        </Field>
      </FormSection>

      <FormActions>
        <Button onClick={onClose} disabled={saving}>
          Cancel
        </Button>
        <Button type="submit" variant="primary" icon={Save} loading={saving}>
          {customer ? "Save changes" : "Create customer"}
        </Button>
      </FormActions>
    </form>
  );
}
