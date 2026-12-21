"use client";

/* The filters of one report. They take effect only on Apply, which writes them to the address. */

import { Filter, X } from "lucide-react";
import { useState, type FormEvent, type ReactNode } from "react";
import { CustomerPicker } from "@/components/erp/customer-picker";
import { ProductPicker } from "@/components/erp/product-picker";
import { FilterPanel, FilterSection } from "@/components/erp/report-kit";
import { Button, IconButton } from "@/components/ui/button";
import { DateInput, Field, Input, Select } from "@/components/ui/form";
import { useCustomers, useProducts } from "@/lib/api/resources";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import type { FilterOptions, ReportDefinition } from "./shared";

export type Values = Record<string, string>;

const LABELS: Record<string, string> = {
  branch_id: "Branch",
  sales_representative_id: "Representative",
  sales_route_id: "Route",
  customer_category_id: "Customer category",
  product_category_id: "Product category",
  warehouse_id: "Warehouse",
  cash_bank_account_id: "Cash/bank account",
  payment_method_id: "Payment method",
  account_code: "Account",
};

export function FilterBar({
  definition,
  options,
  applied,
  onApply,
  onReset,
}: {
  definition: Pick<ReportDefinition, "filters" | "groupings" | "searchable">;
  options: FilterOptions | undefined;
  applied: Values;
  onApply: (values: Values) => void;
  onReset: () => void;
}) {
  const [draft, setDraft] = useState<Values>(applied);
  const { can } = useSession();
  const today = useToday();
  const set = (name: string, value: string) => setDraft((d) => ({ ...d, [name]: value }));

  // Month to date until a period is chosen, as the server does.
  const to = draft.date_to ?? today ?? "";
  const from = draft.date_from ?? (to ? `${to.slice(0, 8)}01` : "");

  const submit = (e: FormEvent) => {
    e.preventDefault();
    onApply(draft);
  };

  const select = (name: string, label: string, list: { value: string; label: string }[], all: string | null) => (
    <Field key={name} label={label}>
      {(props) => (
        <Select {...props} value={draft[name] ?? ""} onChange={(e) => set(name, e.target.value)}>
          {all !== null && <option value="">{all}</option>}
          {list.map((o) => (
            <option key={o.value} value={o.value}>
              {o.label}
            </option>
          ))}
        </Select>
      )}
    </Field>
  );

  const control = (name: string): ReactNode => {
    if (name === "period") {
      return (
        <PeriodFields
          key={name}
          from={from}
          to={to}
          years={options?.financial_years ?? []}
          today={today ?? ""}
          onChange={(date_from, date_to) => setDraft((d) => ({ ...d, date_from, date_to }))}
        />
      );
    }
    if (name === "as_of") {
      return (
        <Field key={name} label="As at">
          {(props) => <DateInput {...props} value={to} onChange={(e) => set("date_to", e.target.value)} />}
        </Field>
      );
    }
    if (name === "customer_id") {
      return can("master_data.customers.view") ? <CustomerField key={name} value={draft[name] ?? ""} onChange={(v) => set(name, v)} /> : null;
    }
    if (name === "product_id") {
      return can("master_data.products.view") ? <ProductField key={name} value={draft[name] ?? ""} onChange={(v) => set(name, v)} /> : null;
    }
    const choice = options?.choices[name];
    if (choice) {
      return select(name, choice.label, Object.entries(choice.options).map(([value, label]) => ({ value, label })), "All");
    }
    const list = options?.references[name];
    return list ? select(name, LABELS[name] ?? name, list, name === "account_code" ? "Choose an account" : "All") : null;
  };

  const groupings = Object.entries(definition.groupings);
  const isDate = (name: string) => name === "period" || name === "as_of";
  const others = definition.filters.filter((n) => !isDate(n)).map(control).filter(Boolean);
  const dates = definition.filters.filter(isDate).map(control);
  const hasOthers = others.length > 0 || groupings.length > 0 || definition.searchable;

  return (
    <FilterPanel
      onSubmit={submit}
      actions={
        <>
          <Button type="submit" variant="primary" icon={Filter} className="rounded-full px-4">
            Apply filters
          </Button>
          <Button variant="ghost" onClick={onReset}>
            Clear all
          </Button>
        </>
      }
    >
      {hasOthers && (
        <FilterSection title="Filters">
          {others}
          {groupings.length > 0 &&
            select(
              "group_by",
              "Group by",
              groupings.map(([value, label]) => ({ value, label })),
              null,
            )}
          {definition.searchable && (
            <Field label="Search">{(props) => <Input {...props} type="search" maxLength={60} value={draft.search ?? ""} onChange={(e) => set("search", e.target.value)} />}</Field>
          )}
        </FilterSection>
      )}
      {dates.length > 0 && <FilterSection title="Date range">{dates}</FilterSection>}
    </FilterPanel>
  );
}

function PeriodFields({
  from,
  to,
  years,
  today,
  onChange,
}: {
  from: string;
  to: string;
  years: FilterOptions["financial_years"];
  today: string;
  onChange: (from: string, to: string) => void;
}) {
  const preset = (value: string) => {
    if (!today) return;
    const [y, m] = today.split("-").map(Number);
    const iso = (d: Date) => d.toISOString().slice(0, 10);
    if (value === "month") onChange(`${today.slice(0, 8)}01`, today);
    else if (value === "last-month") onChange(iso(new Date(Date.UTC(y, m - 2, 1))), iso(new Date(Date.UTC(y, m - 1, 0))));
    else {
      const year = years.find((v) => v.code === value);
      if (year) onChange(year.start_date, year.end_date);
    }
  };

  return (
    <>
      <Field label="Quick period">
        {(props) => (
          <Select {...props} value="" onChange={(e) => preset(e.target.value)}>
            <option value="">Custom dates</option>
            <option value="month">This month</option>
            <option value="last-month">Last month</option>
            {years.map((y) => (
              <option key={y.code} value={y.code}>
                Financial year {y.code}
              </option>
            ))}
          </Select>
        )}
      </Field>
      <Field label="From date">{(props) => <DateInput {...props} value={from} max={to} onChange={(e) => onChange(e.target.value, to)} />}</Field>
      <Field label="To date">{(props) => <DateInput {...props} value={to} min={from} onChange={(e) => onChange(from, e.target.value)} />}</Field>
    </>
  );
}

function Picked({ value, onClear, children }: { value: string; onClear: () => void; children: ReactNode }) {
  return (
    <div className="flex items-start gap-1">
      <div className="min-w-0 flex-1">{children}</div>
      {value && <IconButton icon={X} label="Clear" onClick={onClear} />}
    </div>
  );
}

function CustomerField({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const customers = useCustomers();
  return (
    <Field label="Customer">
      {({ id }) => (
        <Picked value={value} onClear={() => onChange("")}>
          <CustomerPicker id={id} customers={customers.data ?? []} value={value} onChange={onChange} />
        </Picked>
      )}
    </Field>
  );
}

function ProductField({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const products = useProducts();
  return (
    <Field label="Product">
      {({ id }) => (
        <Picked value={value} onClear={() => onChange("")}>
          <ProductPicker id={id} products={products.data ?? []} value={value} onChange={onChange} />
        </Picked>
      )}
    </Field>
  );
}
