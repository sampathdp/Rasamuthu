"use client";

import { useCallback } from "react";
import type { Supplier } from "@/lib/api/types";
import { SearchPicker } from "./search-picker";

const supplierLabel = (s: Supplier) => `${s.name} (${s.code})`;

/** Type-ahead supplier combobox: search by name, code, business name or phone. */
export function SupplierPicker({
  suppliers,
  value,
  onChange,
  invalid,
  id,
  describedBy,
}: {
  suppliers: Supplier[];
  value: string;
  onChange: (supplierId: string) => void;
  invalid?: boolean;
  id?: string;
  describedBy?: string;
}) {
  const matches = useCallback(
    (s: Supplier, t: string) =>
      s.name.toLowerCase().includes(t) ||
      s.code.toLowerCase().includes(t) ||
      (s.business_name?.toLowerCase().includes(t) ?? false) ||
      (s.phone?.toLowerCase().includes(t) ?? false),
    [],
  );

  return (
    <SearchPicker
      items={suppliers}
      value={value}
      onChange={onChange}
      matches={matches}
      label={supplierLabel}
      showSublabelBelow={false}
      placeholder="Search supplier, code or phone…"
      emptyText="No matching active suppliers"
      invalid={invalid}
      id={id}
      describedBy={describedBy}
      listWidth={0}
      renderOption={(s) => (
        <div className="flex items-center justify-between gap-3">
          <span className="min-w-0">
            <span className="block truncate font-medium text-fg">{s.name}</span>
            <span className="block truncate font-mono text-[11px] text-fg-subtle">
              {s.code}
              {s.business_name ? ` · ${s.business_name}` : ""}
            </span>
          </span>
          {s.phone && <span className="shrink-0 text-[12px] text-fg-muted">{s.phone}</span>}
        </div>
      )}
    />
  );
}
