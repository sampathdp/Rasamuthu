"use client";

import { AlertTriangle, ArrowDownLeft, ArrowLeftRight, ArrowUpRight, Boxes, Download, PackageX, Wallet } from "lucide-react";
import { useMemo, useState } from "react";
import { Meter } from "@/components/charts/charts";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput, Select } from "@/components/ui/form";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useBalances, useCategories, useProducts, useWarehouses } from "@/lib/api/resources";
import type { Product, StockBalance, StockMovement } from "@/lib/api/types";
import { downloadCsv } from "@/lib/csv";
import { amount, date, dateTime, int, label, moneyShort, num, qty } from "@/lib/format";
import { useHashRoute } from "@/lib/use-hash-route";
import { StockLevelBadge, stockLevel, type StockLevel } from "@/features/products/products-view";

const LEVEL_LABEL: Record<StockLevel, string> = { ok: "In stock", low: "Low", out: "Out of stock" };

interface StockRow {
  product: Product;
  qty: number;
  value: number;
  reorder: number;
  level: StockLevel;
}

/** Quantity and value per product, and quantity per product and warehouse. */
function indexBalances(balances: StockBalance[] | undefined) {
  const total = new Map<string, { qty: number; value: number }>();
  const perWarehouse = new Map<string, number>();
  for (const b of balances ?? []) {
    const t = total.get(b.product_id) ?? { qty: 0, value: 0 };
    t.qty += num(b.quantity);
    t.value += num(b.total_value);
    total.set(b.product_id, t);
    perWarehouse.set(`${b.product_id}:${b.warehouse_id}`, num(b.quantity));
  }
  return { total, perWarehouse };
}

export function StockOverviewView() {
  const products = useProducts();
  const categories = useCategories();
  const warehouses = useWarehouses();
  const balances = useBalances();
  const [route, go] = useHashRoute();
  const [q, setQ] = useState("");
  const [category, setCategory] = useState("");
  const level = route[0] === "low" || route[0] === "out" || route[0] === "ok" ? route[0] : "";

  const index = useMemo(() => indexBalances(balances.data), [balances.data]);
  const whs = useMemo(() => (warehouses.data ?? []).filter((w) => w.is_active), [warehouses.data]);

  const all = useMemo<StockRow[]>(
    () =>
      (products.data ?? [])
        .filter((p) => p.status === "active" && p.is_stock_tracked)
        .map((p) => {
          const t = index.total.get(p.id) ?? { qty: 0, value: 0 };
          const reorder = num(p.reorder_level);
          return { product: p, qty: t.qty, value: t.value, reorder, level: stockLevel(t.qty, reorder) };
        }),
    [products.data, index],
  );

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return all.filter(
      (r) =>
        (!t || r.product.name.toLowerCase().includes(t) || r.product.code.toLowerCase().includes(t)) &&
        (!category || r.product.category?.id === category) &&
        (!level || r.level === level),
    );
  }, [all, q, category, level]);

  const totalValue = all.reduce((a, r) => a + r.value, 0);
  const count = (lv: StockLevel) => all.filter((r) => r.level === lv).length;
  const onHand = (r: StockRow, warehouseId: string) => index.perWarehouse.get(`${r.product.id}:${warehouseId}`) ?? 0;

  const columns: Column<StockRow>[] = [
    { key: "code", header: "Code", sortValue: (r) => r.product.code, cell: (r) => <span className="font-mono text-[12px] text-fg-muted">{r.product.code}</span> },
    {
      key: "name",
      header: "Product",
      sortValue: (r) => r.product.name,
      cell: (r) => (
        <div className="min-w-[170px]">
          <div className="font-medium">{r.product.name}</div>
          <div className="text-[12px] text-fg-muted">{r.product.category?.name}</div>
        </div>
      ),
    },
    ...whs.slice(0, 4).map<Column<StockRow>>((w) => ({
      key: w.id,
      header: w.name.replace(/ (Store|Depot|Warehouse)$/, ""),
      align: "right",
      sortValue: (r) => onHand(r, w.id),
      cell: (r) => <span className="text-fg-muted">{qty(onHand(r, w.id))}</span>,
      hideBelow: "lg",
    })),
    {
      key: "qty",
      header: "Total on hand",
      align: "right",
      sortValue: (r) => r.qty,
      cell: (r) => (
        <div className="ml-auto w-32">
          <div className={r.level === "out" ? "font-medium text-danger" : r.level === "low" ? "font-medium text-warning" : "font-medium"}>
            {qty(r.qty)} <span className="text-[12px] font-normal text-fg-subtle">{r.product.base_unit?.code}</span>
          </div>
          <div className="mt-1">
            <Meter value={Math.max(r.qty, 0)} max={Math.max(r.reorder * 4, r.qty, 1)} tone={r.level === "out" ? "danger" : r.level === "low" ? "warning" : "success"} label="Stock level" />
          </div>
        </div>
      ),
    },
    { key: "reorder", header: "Reorder", align: "right", sortValue: (r) => r.reorder, cell: (r) => <span className="text-fg-muted">{qty(r.reorder)}</span>, hideBelow: "md" },
    { key: "value", header: "Value (LKR)", align: "right", sortValue: (r) => r.value, cell: (r) => amount(r.value), hideBelow: "sm" },
    { key: "level", header: "Level", sortValue: (r) => ["out", "low", "ok"].indexOf(r.level), cell: (r) => <StockLevelBadge level={r.level} /> },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Stock Overview" }]}
        title="Stock Overview"
        description="Quantity on hand for every active stock-tracked product, valued at weighted average cost."
        actions={
          <Button
            icon={Download}
            disabled={!rows.length}
            onClick={() =>
              downloadCsv(
                "stock-overview.csv",
                ["Code", "Product", ...whs.map((w) => w.name), "Total", "Reorder level", "Value (cost)", "Level"],
                rows.map((r) => [r.product.code, r.product.name, ...whs.map((w) => onHand(r, w.id)), r.qty, r.reorder, r.value.toFixed(2), LEVEL_LABEL[r.level]]),
              )
            }
          >
            Export CSV
          </Button>
        }
      />
      <QueryGate query={products.error ? products : balances}>
        <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
          <StatCard label="Stock value (at cost)" value={moneyShort(totalValue)} icon={Wallet} tone="info" note={`${all.length} stock-tracked products`} />
          <StatCard label="In stock" value={int(count("ok"))} icon={Boxes} tone="success" note="Above reorder level" />
          <StatCard label="Low stock" value={int(count("low"))} icon={AlertTriangle} tone="warning" note="At or below reorder level" />
          <StatCard label="Out of stock" value={int(count("out"))} icon={PackageX} tone="danger" note="Nothing on hand" />
        </div>
        <Card>
          <Toolbar right={<span className="tnum">{rows.length} products</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search product or code…" className="sm:w-64" label="Search stock" />
            <Select aria-label="Filter by category" value={category} onChange={(e) => setCategory(e.target.value)} className="sm:w-44">
              <option value="">All categories</option>
              {(categories.data ?? []).map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
            <Select aria-label="Filter by stock level" value={level} onChange={(e) => go(e.target.value)} className="sm:w-40">
              <option value="">Any stock level</option>
              <option value="ok">In stock</option>
              <option value="low">Low</option>
              <option value="out">Out of stock</option>
            </Select>
            {(q || category || level) && (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setQ("");
                  setCategory("");
                  go("");
                }}
              >
                Clear filters
              </Button>
            )}
          </Toolbar>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.product.id}
            initialSort={{ key: "level", dir: "asc" }}
            pageSize={20}
            caption="Stock overview"
            empty={<EmptyState icon={Boxes} title="No products match" description="Adjust or clear the filters." />}
          />
        </Card>
      </QueryGate>
    </>
  );
}

export function StockByWarehouseView() {
  const warehouses = useWarehouses();
  const balances = useBalances();
  const products = useProducts();
  const [wh, setWh] = useState("");
  const [q, setQ] = useState("");
  const [hideZero, setHideZero] = useState(true);

  const whs = useMemo(() => (warehouses.data ?? []).filter((w) => w.is_active), [warehouses.data]);
  const warehouseId = wh || whs[0]?.id || "";
  const productIndex = useMemo(() => new Map((products.data ?? []).map((p) => [p.id, p])), [products.data]);
  const valueByWarehouse = useMemo(() => {
    const m = new Map<string, number>();
    for (const b of balances.data ?? []) m.set(b.warehouse_id, (m.get(b.warehouse_id) ?? 0) + num(b.total_value));
    return m;
  }, [balances.data]);

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (balances.data ?? []).filter(
      (b) =>
        b.warehouse_id === warehouseId &&
        (!hideZero || num(b.quantity) !== 0) &&
        (!t || b.product_name.toLowerCase().includes(t) || b.product_code.toLowerCase().includes(t)),
    );
  }, [balances.data, warehouseId, q, hideZero]);

  const w = whs.find((x) => x.id === warehouseId);
  const value = rows.reduce((a, r) => a + num(r.total_value), 0);

  const columns: Column<StockBalance>[] = [
    { key: "code", header: "Code", sortValue: (r) => r.product_code, cell: (r) => <span className="font-mono text-[12px] text-fg-muted">{r.product_code}</span> },
    { key: "name", header: "Product", sortValue: (r) => r.product_name, cell: (r) => <span className="font-medium">{r.product_name}</span> },
    {
      key: "cat",
      header: "Category",
      sortValue: (r) => productIndex.get(r.product_id)?.category?.name ?? "",
      cell: (r) => <span className="text-fg-muted">{productIndex.get(r.product_id)?.category?.name}</span>,
      hideBelow: "md",
    },
    {
      key: "qty",
      header: "On hand",
      align: "right",
      sortValue: (r) => num(r.quantity),
      cell: (r) => (
        <span className="font-medium">
          {qty(num(r.quantity))} <span className="text-[12px] font-normal text-fg-subtle">{r.unit}</span>
        </span>
      ),
    },
    { key: "cost", header: "Avg. unit cost", align: "right", sortValue: (r) => num(r.average_unit_cost), cell: (r) => amount(num(r.average_unit_cost)), hideBelow: "sm" },
    { key: "value", header: "Value (LKR)", align: "right", sortValue: (r) => num(r.total_value), cell: (r) => amount(num(r.total_value)) },
  ];

  return (
    <>
      <PageHeader crumbs={[{ label: "Inventory" }, { label: "Stock by Warehouse" }]} title="Stock by Warehouse" description="Quantities held at a single location." />
      <QueryGate query={warehouses.error ? warehouses : balances}>
        <div className="mb-4 grid grid-cols-1 gap-2 sm:grid-cols-3" role="tablist" aria-label="Warehouse">
          {whs.map((x) => {
            const on = x.id === warehouseId;
            return (
              <button
                key={x.id}
                role="tab"
                aria-selected={on}
                onClick={() => setWh(x.id)}
                className={`rounded-xl border p-4 text-left transition-colors ${on ? "border-accent bg-accent-soft ring-1 ring-accent" : "border-border bg-surface hover:bg-surface-2"}`}
              >
                <div className="text-[12px] text-fg-muted">
                  {x.code} · {label(x.warehouse_type)}
                </div>
                <div className="font-medium text-fg">{x.name}</div>
                <div className="mt-1 font-display text-lg font-semibold tnum">{moneyShort(valueByWarehouse.get(x.id) ?? 0)}</div>
              </button>
            );
          })}
        </div>
        <Card>
          <Toolbar right={<span className="tnum">{rows.length} products · {moneyShort(value)}</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search product or code…" className="sm:w-64" label="Search warehouse stock" />
            <label className="flex items-center gap-2 text-[13px] text-fg-muted">
              <input type="checkbox" checked={hideZero} onChange={(e) => setHideZero(e.target.checked)} className="size-4 accent-[var(--accent)]" />
              Hide products with zero stock
            </label>
          </Toolbar>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => `${r.product_id}:${r.warehouse_id}`}
            initialSort={{ key: "name", dir: "asc" }}
            pageSize={20}
            caption={`Stock at ${w?.name ?? "warehouse"}`}
            empty={<EmptyState icon={Boxes} title="No stock at this location" description="Post a GRN to receive goods here." />}
          />
        </Card>
        {w && (
          <p className="mt-3 text-[12px] text-fg-subtle">
            {[w.branch?.name, w.address, w.allow_negative_stock ? "Negative stock allowed" : null].filter(Boolean).join(" · ")}
          </p>
        )}
      </QueryGate>
    </>
  );
}

const MOVEMENT_TYPES = [
  "opening_stock",
  "purchase_receipt",
  "purchase_return",
  "sales_issue",
  "sales_return",
  "transfer_out",
  "transfer_in",
  "adjustment_in",
  "adjustment_out",
  "count_gain",
  "count_loss",
  "damage_write_off",
  "production_issue",
  "production_receipt",
  "production_wastage",
  "reversal",
];

/** At most this many recent movements are loaded for one set of filters. */
const MOVEMENT_LIMIT = 1000;

export function StockMovementsView() {
  const warehouses = useWarehouses();
  const [q, setQ] = useState("");
  const [type, setType] = useState("");
  const [wh, setWh] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = { movement_type: type || undefined, warehouse_id: wh || undefined, date_from: from || undefined, date_to: to || undefined };
  const movements = useQuery<StockMovement[]>(`${PATHS.movements}:${JSON.stringify(filters)}`, () =>
    fetchAll<StockMovement>(PATHS.movements, filters, 200, MOVEMENT_LIMIT / 200),
  );

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (movements.data ?? []).filter(
      (m) => !t || (m.source_reference ?? "").toLowerCase().includes(t) || m.product_name.toLowerCase().includes(t) || m.product_code.toLowerCase().includes(t),
    );
  }, [movements.data, q]);

  const inCount = rows.filter((m) => num(m.quantity) > 0).length;
  const outCount = rows.filter((m) => num(m.quantity) < 0).length;

  const columns: Column<StockMovement>[] = [
    {
      key: "date",
      header: "Date",
      sortValue: (m) => m.movement_date + m.created_at,
      cell: (m) => (
        <div className="tnum">
          <div>{date(m.movement_date)}</div>
          <div className="text-[11px] text-fg-subtle">{dateTime(m.created_at)}</div>
        </div>
      ),
    },
    {
      key: "product",
      header: "Product",
      sortValue: (m) => m.product_name,
      cell: (m) => (
        <div className="min-w-[160px]">
          <div className="font-medium">{m.product_name}</div>
          <div className="font-mono text-[11px] text-fg-subtle">{m.product_code}</div>
        </div>
      ),
    },
    { key: "wh", header: "Warehouse", sortValue: (m) => m.warehouse_code, cell: (m) => m.warehouse_code, hideBelow: "md" },
    {
      key: "counterpart",
      header: "Other side",
      sortValue: (m) => m.counterpart_warehouse_code ?? "",
      cell: (m) => (m.counterpart_warehouse_code ? <span className="text-fg-muted">{num(m.quantity) < 0 ? "To" : "From"} {m.counterpart_warehouse_code}</span> : "—"),
      hideBelow: "lg",
    },
    { key: "type", header: "Type", sortValue: (m) => m.movement_type, cell: (m) => <Badge tone={num(m.quantity) < 0 ? "danger" : "success"}>{label(m.movement_type)}</Badge> },
    {
      key: "ref",
      header: "Reference",
      sortValue: (m) => m.source_reference ?? "",
      cell: (m) => <span className="font-mono text-[12px] text-fg-muted">{m.source_reference ?? "—"}</span>,
      hideBelow: "sm",
    },
    {
      key: "qty",
      header: "Qty",
      align: "right",
      sortValue: (m) => num(m.quantity),
      cell: (m) => {
        const n = num(m.quantity);
        return (
          <span className={`inline-flex items-center gap-1 font-medium ${n < 0 ? "text-danger" : "text-success"}`}>
            {n < 0 ? <ArrowUpRight className="size-3.5" aria-hidden /> : <ArrowDownLeft className="size-3.5" aria-hidden />}
            {n > 0 ? "+" : ""}
            {qty(n)}
          </span>
        );
      },
    },
    { key: "cost", header: "Value (LKR)", align: "right", sortValue: (m) => num(m.total_cost), cell: (m) => <span className="text-fg-muted">{amount(num(m.total_cost))}</span>, hideBelow: "lg" },
    {
      key: "bal",
      header: "Balance",
      align: "right",
      sortValue: (m) => num(m.bucket_quantity_after),
      cell: (m) => <span className="text-fg-muted">{qty(num(m.bucket_quantity_after))}</span>,
      hideBelow: "lg",
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Stock Movements" }]}
        title="Stock Movements"
        description="The inventory ledger: every posted receipt, issue, transfer and adjustment."
      />
      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Movements shown" value={int(rows.length)} icon={ArrowLeftRight} note={movements.data?.length === MOVEMENT_LIMIT ? `Latest ${int(MOVEMENT_LIMIT)}; narrow the filters` : undefined} />
        <StatCard label="Stock in" value={int(inCount)} icon={ArrowDownLeft} tone="success" note="Receipts, returns, transfers in" />
        <StatCard label="Stock out" value={int(outCount)} icon={ArrowUpRight} tone="danger" note="Sales, transfers out, write-offs" />
      </div>
      <Card>
        <Toolbar right={<span className="tnum">{rows.length} movements</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Product, code or reference…" className="sm:w-64" label="Search movements" />
          <Select aria-label="Filter by type" value={type} onChange={(e) => setType(e.target.value)} className="sm:w-44">
            <option value="">All types</option>
            {MOVEMENT_TYPES.map((t) => (
              <option key={t} value={t}>
                {label(t)}
              </option>
            ))}
          </Select>
          <Select aria-label="Filter by warehouse" value={wh} onChange={(e) => setWh(e.target.value)} className="sm:w-48">
            <option value="">All warehouses</option>
            {(warehouses.data ?? []).map((w) => (
              <option key={w.id} value={w.id}>
                {w.name}
              </option>
            ))}
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
          {(q || type || wh || from || to) && (
            <Button
              variant="ghost"
              size="sm"
              onClick={() => {
                setQ("");
                setType("");
                setWh("");
                setFrom("");
                setTo("");
              }}
            >
              Clear filters
            </Button>
          )}
        </Toolbar>
        <QueryGate query={movements}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(m) => m.id}
            initialSort={{ key: "date", dir: "desc" }}
            pageSize={20}
            dense
            caption="Stock movements"
            empty={<EmptyState icon={ArrowLeftRight} title="No movements match" description="Adjust or clear the filters." />}
          />
        </QueryGate>
      </Card>
    </>
  );
}
