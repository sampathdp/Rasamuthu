"use client";

import { useCallback } from "react";
import { cn } from "@/lib/cn";
import { qty } from "@/lib/format";
import type { Product } from "@/lib/api/types";
import { SearchPicker } from "./search-picker";

const productLabel = (p: Product) => p.name;
const productCode = (p: Product) => p.code;

/** Type-ahead product combobox for document lines. */
export function ProductPicker({
  products,
  value,
  onChange,
  stockFor,
  usedIds,
  invalid,
  id,
  describedBy,
}: {
  products: Product[];
  value: string;
  onChange: (productId: string) => void;
  /** Stock to show next to each option (e.g. in the selected warehouse). */
  stockFor?: (p: Product) => number;
  /** Products already on other lines — shown as "on another line". */
  usedIds?: Set<string>;
  invalid?: boolean;
  id?: string;
  describedBy?: string;
}) {
  const matches = useCallback((p: Product, t: string) => p.name.toLowerCase().includes(t) || p.code.toLowerCase().includes(t), []);

  return (
    <SearchPicker
      items={products}
      value={value}
      onChange={onChange}
      matches={matches}
      label={productLabel}
      sublabel={productCode}
      placeholder="Search product or SKU…"
      emptyText="No matching active products"
      invalid={invalid}
      id={id}
      describedBy={describedBy}
      renderOption={(p) => {
        const stock = stockFor?.(p);
        const used = usedIds?.has(p.id) && p.id !== value;
        return (
          <div className={cn("flex items-center justify-between gap-3", used && "opacity-60")}>
            <span className="min-w-0">
              <span className="block truncate font-medium text-fg">{p.name}</span>
              <span className="block font-mono text-[11px] text-fg-subtle">
                {p.code}
                {used ? " · on another line" : ""}
              </span>
            </span>
            {stock !== undefined && (
              <span className={cn("shrink-0 text-[12px] tnum", stock <= 0 ? "text-danger" : stock <= Number.parseFloat(p.reorder_level) ? "text-warning" : "text-fg-muted")}>
                {qty(stock)} {p.base_unit?.code ?? ""}
              </span>
            )}
          </div>
        );
      }}
    />
  );
}
