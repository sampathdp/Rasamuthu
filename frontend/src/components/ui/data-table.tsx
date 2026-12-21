"use client";

import { ArrowDown, ArrowUp, ArrowUpDown, ChevronLeft, ChevronRight } from "lucide-react";
import { useId, useMemo, useState, type ReactNode } from "react";
import { reportTable } from "@/components/erp/report-kit";
import { cn } from "@/lib/cn";
import { EmptyState } from "./states";

export interface Column<T> {
  key: string;
  header: ReactNode;
  cell: (row: T) => ReactNode;
  /** Value used for sorting. Omit to make the column unsortable. */
  sortValue?: (row: T) => string | number;
  align?: "left" | "right" | "center";
  /** Hide below a breakpoint to keep narrow screens readable. */
  hideBelow?: "sm" | "md" | "lg" | "xl";
  className?: string;
  width?: string;
}

const HIDE: Record<NonNullable<Column<unknown>["hideBelow"]>, string> = {
  sm: "hidden sm:table-cell",
  md: "hidden md:table-cell",
  lg: "hidden lg:table-cell",
  xl: "hidden xl:table-cell",
};

export function DataTable<T>({
  rows,
  columns,
  rowKey,
  onRowClick,
  empty,
  pageSize: initialPageSize = 10,
  initialSort,
  footer,
  dense,
  caption,
  paginate = true,
  report,
}: {
  rows: T[];
  columns: Column<T>[];
  rowKey: (row: T) => string;
  onRowClick?: (row: T) => void;
  empty?: ReactNode;
  pageSize?: number;
  initialSort?: { key: string; dir: "asc" | "desc" };
  footer?: ReactNode;
  dense?: boolean;
  caption?: string;
  /** Set false when the rows are already one server page; hides the built-in pager. */
  paginate?: boolean;
  /** The report look: sticky header, hover rows and a pinned footer. */
  report?: boolean;
}) {
  const [sort, setSort] = useState(initialSort ?? null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(initialPageSize);

  const sorted = useMemo(() => {
    if (!sort) return rows;
    const col = columns.find((c) => c.key === sort.key);
    if (!col?.sortValue) return rows;
    const dir = sort.dir === "asc" ? 1 : -1;
    return [...rows].sort((a, b) => {
      const va = col.sortValue!(a);
      const vb = col.sortValue!(b);
      if (typeof va === "number" && typeof vb === "number") return (va - vb) * dir;
      return String(va).localeCompare(String(vb), undefined, { numeric: true }) * dir;
    });
  }, [rows, sort, columns]);

  const pages = paginate ? Math.max(1, Math.ceil(sorted.length / pageSize)) : 1;
  const current = Math.min(page, pages);
  const visible = paginate ? sorted.slice((current - 1) * pageSize, current * pageSize) : sorted;

  const toggleSort = (key: string) => {
    setSort((s) => (s?.key !== key ? { key, dir: "asc" } : s.dir === "asc" ? { key, dir: "desc" } : null));
    setPage(1);
  };

  const pad = dense ? "px-3 py-2" : "px-4 py-2.5";

  return (
    <div>
      <div className={report ? reportTable.scroll : "scrollbar-thin relative overflow-x-auto"}>
        <table className={report ? reportTable.table : "w-full border-collapse text-[13px]"}>
          {caption && <caption className="sr-only">{caption}</caption>}
          <thead>
            <tr className={report ? undefined : "border-b border-border bg-surface-2/70"}>
              {columns.map((c) => {
                const active = sort?.key === c.key;
                const sortable = !!c.sortValue;
                const Arrow = !active ? ArrowUpDown : sort!.dir === "asc" ? ArrowUp : ArrowDown;
                return (
                  <th
                    key={c.key}
                    scope="col"
                    style={c.width ? { width: c.width } : undefined}
                    aria-sort={active ? (sort!.dir === "asc" ? "ascending" : "descending") : undefined}
                    className={cn(
                      report ? reportTable.head : "text-[11px] font-semibold uppercase tracking-wider text-fg-subtle",
                      "whitespace-nowrap",
                      !report && (dense ? "px-3 py-2" : "px-4 py-2.5"),
                      c.align === "right" ? "text-right" : c.align === "center" ? "text-center" : "text-left",
                      c.hideBelow && HIDE[c.hideBelow],
                    )}
                  >
                    {sortable ? (
                      <button
                        type="button"
                        onClick={() => toggleSort(c.key)}
                        className={cn(
                          "inline-flex items-center gap-1 rounded uppercase tracking-wider hover:text-fg",
                          active && "text-fg",
                          c.align === "right" && "flex-row-reverse",
                        )}
                      >
                        {c.header}
                        <Arrow className={cn("size-3", !active && "opacity-40")} aria-hidden />
                      </button>
                    ) : (
                      c.header
                    )}
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {visible.length === 0 ? (
              <tr>
                <td colSpan={columns.length}>{empty ?? <EmptyState title="No records found" />}</td>
              </tr>
            ) : (
              visible.map((r) => (
                <tr
                  key={rowKey(r)}
                  onClick={onRowClick ? () => onRowClick(r) : undefined}
                  className={cn(
                    report ? reportTable.row : "border-b border-border last:border-b-0 transition-colors",
                    onRowClick && "cursor-pointer hover:bg-surface-2",
                  )}
                >
                  {columns.map((c) => (
                    <td
                      key={c.key}
                      className={cn(
                        report ? reportTable.cell : cn(pad, "align-middle text-fg"),
                        c.align === "right" ? "text-right tnum" : c.align === "center" ? "text-center" : "text-left",
                        c.hideBelow && HIDE[c.hideBelow],
                        c.className,
                      )}
                    >
                      {c.cell(r)}
                    </td>
                  ))}
                </tr>
              ))
            )}
          </tbody>
          {footer && <tfoot>{footer}</tfoot>}
        </table>
      </div>
      {paginate && sorted.length > 0 && (
        <Pagination
          page={current}
          pages={pages}
          total={sorted.length}
          pageSize={pageSize}
          onPage={setPage}
          onPageSize={(n) => {
            setPageSize(n);
            setPage(1);
          }}
        />
      )}
    </div>
  );
}

export function Pagination({
  page,
  pages,
  total,
  pageSize,
  onPage,
  onPageSize,
}: {
  page: number;
  pages: number;
  total: number;
  pageSize: number;
  onPage: (p: number) => void;
  onPageSize: (n: number) => void;
}) {
  const sizeId = useId();
  const from = (page - 1) * pageSize + 1;
  const to = Math.min(total, page * pageSize);
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border px-4 py-2.5 text-[13px] text-fg-muted">
      <div className="flex items-center gap-2">
        <label htmlFor={sizeId} className="hidden sm:inline">
          Rows
        </label>
        <select
          id={sizeId}
          value={pageSize}
          onChange={(e) => onPageSize(Number(e.target.value))}
          className="h-8 rounded-md border border-border-strong bg-surface px-2 text-[13px] text-fg focus:outline-none focus:ring-2 focus:ring-accent/25"
        >
          {[10, 20, 50].map((n) => (
            <option key={n} value={n}>
              {n}
            </option>
          ))}
        </select>
        <span className="tnum">
          {from}–{to} of {total}
        </span>
      </div>
      <div className="flex items-center gap-1">
        <button
          type="button"
          onClick={() => onPage(page - 1)}
          disabled={page <= 1}
          aria-label="Previous page"
          className="grid size-8 place-items-center rounded-md border border-border-strong bg-surface text-fg hover:bg-surface-2 disabled:opacity-40"
        >
          <ChevronLeft className="size-4" />
        </button>
        <span className="tnum px-2">
          Page {page} of {pages}
        </span>
        <button
          type="button"
          onClick={() => onPage(page + 1)}
          disabled={page >= pages}
          aria-label="Next page"
          className="grid size-8 place-items-center rounded-md border border-border-strong bg-surface text-fg hover:bg-surface-2 disabled:opacity-40"
        >
          <ChevronRight className="size-4" />
        </button>
      </div>
    </div>
  );
}
