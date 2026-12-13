"use client";

import { ChevronDown } from "lucide-react";
import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { cn } from "@/lib/cn";

const LIST_MAX_HEIGHT = 288; // matches max-h-72
const GAP = 4;

type Pos = { left: number; width: number; top?: number; bottom?: number; maxHeight: number };

/**
 * Generic type-ahead combobox (ARIA combobox pattern). The option list is rendered
 * in a portal with fixed positioning so it is never clipped by scrolling/overflow
 * containers such as tables or cards.
 */
export function SearchPicker<T extends { id: string }>({
  items,
  value,
  onChange,
  matches,
  label,
  sublabel,
  renderOption,
  placeholder,
  emptyText = "No matches",
  invalid,
  id,
  describedBy,
  className,
  listWidth = 420,
  showSublabelBelow = true,
}: {
  items: T[];
  value: string;
  onChange: (id: string) => void;
  /** Return true when the item matches the lower-cased, trimmed query. */
  matches: (item: T, query: string) => boolean;
  /** Text shown in the input for the selected item. */
  label: (item: T) => string;
  /** Small mono text shown under the input for the selected item. */
  sublabel?: (item: T) => ReactNode;
  renderOption: (item: T, state: { active: boolean; selected: boolean }) => ReactNode;
  placeholder?: string;
  emptyText?: string;
  invalid?: boolean;
  id?: string;
  describedBy?: string;
  className?: string;
  /** Preferred list width in px; never narrower than the input. */
  listWidth?: number;
  showSublabelBelow?: boolean;
}) {
  const genId = useId();
  const inputId = id ?? genId;
  const listId = `${inputId}-list`;
  const selected = items.find((p) => p.id === value);
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [active, setActive] = useState(0);
  const [pos, setPos] = useState<Pos | null>(null);
  const boxRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const listRef = useRef<HTMLUListElement>(null);

  const results = useMemo(() => {
    const t = query.trim().toLowerCase();
    const list = t ? items.filter((p) => matches(p, t)) : items;
    return list.slice(0, 50);
  }, [items, query, matches]);

  const close = useCallback(() => {
    setOpen(false);
    setQuery("");
  }, []);

  const place = useCallback(() => {
    const el = inputRef.current;
    if (!el) return;
    const r = el.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const width = Math.min(Math.max(r.width, listWidth), vw - 16);
    const left = Math.max(8, Math.min(r.left, vw - width - 8));
    const below = vh - r.bottom - GAP - 8;
    const above = r.top - GAP - 8;
    if (below >= Math.min(LIST_MAX_HEIGHT, 160) || below >= above) {
      setPos({ left, width, top: r.bottom + GAP, maxHeight: Math.min(LIST_MAX_HEIGHT, below) });
    } else {
      setPos({ left, width, bottom: vh - r.top + GAP, maxHeight: Math.min(LIST_MAX_HEIGHT, above) });
    }
  }, [listWidth]);

  useLayoutEffect(() => {
    if (!open) return;
    place();
    window.addEventListener("resize", place);
    window.addEventListener("scroll", place, true);
    return () => {
      window.removeEventListener("resize", place);
      window.removeEventListener("scroll", place, true);
    };
  }, [open, place]);

  useEffect(() => {
    if (!open) return;
    const onDown = (e: MouseEvent) => {
      const t = e.target as Node;
      if (!boxRef.current?.contains(t) && !listRef.current?.contains(t)) close();
    };
    document.addEventListener("mousedown", onDown);
    return () => document.removeEventListener("mousedown", onDown);
  }, [open, close]);

  useEffect(() => {
    listRef.current?.querySelector<HTMLElement>(`[data-index="${active}"]`)?.scrollIntoView({ block: "nearest" });
  }, [active]);

  const choose = (p: T) => {
    onChange(p.id);
    close();
  };

  return (
    <div ref={boxRef} className={cn("relative min-w-[200px]", className)}>
      <input
        ref={inputRef}
        id={inputId}
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-invalid={invalid || undefined}
        aria-describedby={describedBy}
        aria-activedescendant={open && results[active] ? `${listId}-${active}` : undefined}
        autoComplete="off"
        placeholder={placeholder}
        value={open ? query : selected ? label(selected) : ""}
        onFocus={() => {
          setOpen(true);
          setActive(0);
        }}
        onClick={() => setOpen(true)}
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
              close();
            }
          } else if (e.key === "Tab") {
            close();
          }
        }}
        className={cn(
          "h-9 w-full rounded-lg border bg-surface pl-3 pr-8 text-sm text-fg placeholder:text-fg-subtle focus:outline-none focus:ring-2",
          invalid ? "border-danger focus:ring-danger/20" : "border-border-strong focus:border-accent focus:ring-accent/25",
        )}
      />
      <ChevronDown className="pointer-events-none absolute right-2.5 top-[18px] size-4 -translate-y-1/2 text-fg-subtle" aria-hidden />
      {showSublabelBelow && selected && !open && sublabel && <div className="mt-0.5 truncate font-mono text-[11px] text-fg-subtle">{sublabel(selected)}</div>}
      {open &&
        pos &&
        createPortal(
          <ul
            ref={listRef}
            id={listId}
            role="listbox"
            style={{ position: "fixed", left: pos.left, width: pos.width, top: pos.top, bottom: pos.bottom, maxHeight: pos.maxHeight }}
            className="scrollbar-thin z-[60] overflow-y-auto rounded-lg border border-border bg-surface py-1 shadow-pop"
          >
            {results.length === 0 && <li className="px-3 py-3 text-center text-[13px] text-fg-muted">{emptyText}</li>}
            {results.map((p, i) => (
              <li
                key={p.id}
                id={`${listId}-${i}`}
                data-index={i}
                role="option"
                aria-selected={p.id === value}
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => choose(p)}
                onMouseEnter={() => setActive(i)}
                className={cn("cursor-pointer px-3 py-2 text-[13px]", i === active ? "bg-accent-soft" : "")}
              >
                {renderOption(p, { active: i === active, selected: p.id === value })}
              </li>
            ))}
          </ul>,
          document.body,
        )}
    </div>
  );
}
