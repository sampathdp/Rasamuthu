"use client";

import { ChevronDown } from "lucide-react";
import { useEffect, useId, useMemo, useRef, useState } from "react";
import { cn } from "@/lib/cn";
import { qty } from "@/lib/format";
import type { Product } from "@/lib/api/types";

/** Type-ahead product combobox for document lines (ARIA combobox pattern). */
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
  const genId = useId();
  const inputId = id ?? genId;
  const listId = `${inputId}-list`;
  const selected = products.find((p) => p.id === value);
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [active, setActive] = useState(0);
  const boxRef = useRef<HTMLDivElement>(null);
  const listRef = useRef<HTMLUListElement>(null);

  const results = useMemo(() => {
    const t = query.trim().toLowerCase();
    const list = t ? products.filter((p) => p.name.toLowerCase().includes(t) || p.code.toLowerCase().includes(t)) : products;
    return list.slice(0, 50);
  }, [products, query]);

  useEffect(() => {
    if (!open) return;
    const onDown = (e: MouseEvent) => {
      if (!boxRef.current?.contains(e.target as Node)) {
        setOpen(false);
        setQuery("");
      }
    };
    document.addEventListener("mousedown", onDown);
    return () => document.removeEventListener("mousedown", onDown);
  }, [open]);

  useEffect(() => {
    listRef.current?.querySelector<HTMLElement>(`[data-index="${active}"]`)?.scrollIntoView({ block: "nearest" });
  }, [active]);

  const choose = (p: Product) => {
    onChange(p.id);
    setOpen(false);
    setQuery("");
  };

  return (
    <div ref={boxRef} className="relative min-w-[200px]">
      <input
        id={inputId}
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-invalid={invalid || undefined}
        aria-describedby={describedBy}
        aria-activedescendant={open && results[active] ? `${listId}-${active}` : undefined}
        autoComplete="off"
        placeholder="Search product or SKU…"
        value={open ? query : selected ? selected.name : ""}
        onFocus={() => {
          setOpen(true);
          setActive(0);
        }}
        onChange={(e) => {
          setQuery(e.target.value);
          setActive(0);
          setOpen(true);
        }}
        onKeyDown={(e) => {
          if (e.key === "ArrowDown") {
            e.preventDefault();
            setOpen(true);
            setActive((a) => Math.min(results.length - 1, a + 1));
          } else if (e.key === "ArrowUp") {
            e.preventDefault();
            setActive((a) => Math.max(0, a - 1));
          } else if (e.key === "Enter") {
            if (open && results[active]) {
              e.preventDefault();
              choose(results[active]);
            }
          } else if (e.key === "Escape") {
            if (open) {
              e.stopPropagation();
              setOpen(false);
              setQuery("");
            }
          } else if (e.key === "Tab") {
            setOpen(false);
            setQuery("");
          }
        }}
        className={cn(
          "h-9 w-full rounded-lg border bg-surface pl-3 pr-8 text-sm text-fg placeholder:text-fg-subtle focus:outline-none focus:ring-2",
          invalid ? "border-danger focus:ring-danger/20" : "border-border-strong focus:border-accent focus:ring-accent/25",
        )}
      />
      <ChevronDown className="pointer-events-none absolute right-2.5 top-1/2 size-4 -translate-y-1/2 text-fg-subtle" aria-hidden />
      {selected && !open && <div className="mt-0.5 truncate font-mono text-[11px] text-fg-subtle">{selected.code}</div>}
      {open && (
        <ul
          ref={listRef}
          id={listId}
          role="listbox"
          className="scrollbar-thin absolute left-0 top-10 z-30 max-h-72 w-[min(420px,85vw)] overflow-y-auto rounded-lg border border-border bg-surface py-1 shadow-pop"
        >
          {results.length === 0 && <li className="px-3 py-3 text-center text-[13px] text-fg-muted">No matching active products</li>}
          {results.map((p, i) => {
            const stock = stockFor?.(p);
            const used = usedIds?.has(p.id) && p.id !== value;
            return (
              <li
                key={p.id}
                id={`${listId}-${i}`}
                data-index={i}
                role="option"
                aria-selected={p.id === value}
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => choose(p)}
                onMouseEnter={() => setActive(i)}
                className={cn(
                  "flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-[13px]",
                  i === active ? "bg-accent-soft" : "",
                  used && "opacity-60",
                )}
              >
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
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}
