"use client";

import { useCallback } from "react";
import type { Customer } from "@/lib/api/types";
import { SearchPicker } from "./search-picker";

const customerLabel = (c: Customer) => `${c.name} (${c.code})`;

/** Type-ahead customer combobox: search by name, code, business name or phone. */
export function CustomerPicker({
  customers,
  value,
  onChange,
  invalid,
  id,
  describedBy,
}: {
  customers: Customer[];
  value: string;
  onChange: (customerId: string) => void;
  invalid?: boolean;
  id?: string;
  describedBy?: string;
}) {
  const matches = useCallback(
    (c: Customer, t: string) =>
      c.name.toLowerCase().includes(t) ||
      c.code.toLowerCase().includes(t) ||
      (c.business_name?.toLowerCase().includes(t) ?? false) ||
      (c.phone?.toLowerCase().includes(t) ?? false),
    [],
  );

  return (
    <SearchPicker
      items={customers}
      value={value}
      onChange={onChange}
      matches={matches}
      label={customerLabel}
      showSublabelBelow={false}
      placeholder="Search customer, code or phone…"
      emptyText="No matching active customers"
      invalid={invalid}
      id={id}
      describedBy={describedBy}
      listWidth={0}
      renderOption={(c) => (
        <div className="flex items-center justify-between gap-3">
          <span className="min-w-0">
            <span className="block truncate font-medium text-fg">{c.name}</span>
            <span className="block truncate font-mono text-[11px] text-fg-subtle">
              {c.code}
              {c.business_name ? ` · ${c.business_name}` : ""}
            </span>
          </span>
          {(c.sales_route?.name || c.phone) && <span className="shrink-0 text-[12px] text-fg-muted">{c.sales_route?.name ?? c.phone}</span>}
        </div>
      )}
    />
  );
}
