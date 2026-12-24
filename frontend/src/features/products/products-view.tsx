"use client";

import { AlertTriangle, Boxes, Download, FileUp, Package, PackageX, Pencil, Plus, Power, Wallet } from "lucide-react";
import { useMemo, useState } from "react";
import { ImportDialog, type ImportColumn } from "@/components/erp/import-dialog";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { SearchInput, Select } from "@/components/ui/form";
import { ConfirmDialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, priceIndex, useBalances, useCategories, useCurrentPrices, usePriceLists, useProducts } from "@/lib/api/resources";
import type { Product, StockMovement } from "@/lib/api/types";
import { downloadCsv } from "@/lib/csv";
import { amount, date, int, label, money, moneyShort, num, pct, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import { ProductFormDialog } from "./product-form";

export type StockLevel = "ok" | "low" | "out";
const LEVEL_LABEL: Record<StockLevel, string> = { ok: "In stock", low: "Low", out: "Out of stock" };

export function stockLevel(onHand: number, reorderLevel: number): StockLevel {
  if (onHand <= 0) return "out";
  if (onHand <= reorderLevel) return "low";
  return "ok";
}

export function StockLevelBadge({ level }: { level: StockLevel }) {
  return <StatusBadge status={LEVEL_LABEL[level]} />;
}

const IMPORT_COLUMNS: ImportColumn[] = [
  { header: "Code", required: true, example: "FG-CHILLI-100", note: "updates the product if it exists" },
  { header: "Name", required: true, example: "Chilli powder 100g" },
  { header: "Category Code", required: true, example: "SPICES" },
  { header: "Product Type", required: true, example: "Finished good", note: "e.g. Raw material, Finished good, Trading good" },
  { header: "Base Unit Code", required: true, example: "PKT" },
  { header: "Sales Unit Code" },
  { header: "Purchase Unit Code" },
  { header: "Tax Category Code" },
  { header: "Barcode" },
  { header: "Short Name" },
  { header: "Description" },
  { header: "Standard Cost", example: "85.50" },
  { header: "Reorder Level", example: "20" },
  { header: "Reorder Quantity" },
  { header: "Net Weight Grams", example: "100" },
  { header: "Shelf Life Days" },
  { header: "Is Stock Tracked", note: "Yes / No" },
  { header: "Is Batch Tracked", note: "Yes / No" },
  { header: "Is Sellable", note: "Yes / No" },
  { header: "Is Purchasable", note: "Yes / No" },
  { header: "Is Manufactured", note: "Yes / No" },
];

const IMPORT_NOTES = [
  "Category, units and tax category are given by their code.",
  "Empty cells leave an existing product's value unchanged. Selling prices and alternative units are not imported.",
  "Sales and purchase units must convert to the base unit.",
];

export function ProductsView() {
  const products = useProducts();
  const categories = useCategories();
  const { can } = useSession();
  const today = useToday();
  const showStock = can("inventory.view");
  const balances = useBalances(showStock);
  const priceLists = usePriceLists();
  const defaultList = priceLists.data?.find((l) => l.is_default && l.is_active);
  const prices = useCurrentPrices(today, defaultList?.id, can("pricing.view"));
  const toast = useToast();

  const [q, setQ] = useState("");
  const [category, setCategory] = useState("");
  const [level, setLevel] = useState("");
  const [status, setStatus] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [editing, setEditing] = useState<Product | null>(null);
  const [viewId, setViewId] = useState<string | null>(null);
  const [confirmStatus, setConfirmStatus] = useState(false);

  const all = useMemo(() => products.data ?? [], [products.data]);
  const priceOf = useMemo(() => priceIndex(prices.data), [prices.data]);
  const stock = useMemo(() => {
    const onHand = new Map<string, number>();
    const value = new Map<string, number>();
    for (const b of balances.data ?? []) {
      onHand.set(b.product_id, (onHand.get(b.product_id) ?? 0) + num(b.quantity));
      value.set(b.product_id, (value.get(b.product_id) ?? 0) + num(b.total_value));
    }
    return { onHand, value };
  }, [balances.data]);

  const levelOf = (p: Product) => stockLevel(stock.onHand.get(p.id) ?? 0, num(p.reorder_level));

  const rows = useMemo(() => {
    const term = q.trim().toLowerCase();
    return all.filter(
      (p) =>
        (!term || [p.name, p.code, p.barcode, p.category?.name].some((f) => (f ?? "").toLowerCase().includes(term))) &&
        (!category || p.category?.id === category) &&
        (!level || (p.is_stock_tracked && stockLevel(stock.onHand.get(p.id) ?? 0, num(p.reorder_level)) === level)) &&
        (!status || p.status === status),
    );
  }, [all, q, category, level, status, stock]);

  const viewing = viewId ? all.find((p) => p.id === viewId) ?? null : null;
  const movements = useQuery(viewing && showStock ? `${PATHS.movements}:product:${viewing.id}` : null, async () => {
    const res = await api.get<{ data: StockMovement[] }>(PATHS.movements, { product_id: viewing!.id, per_page: 8 });
    return res.data;
  });

  const filtersOn = !!(q || category || level || status);
  const tracked = all.filter((p) => p.status === "active" && p.is_stock_tracked);
  const lowCount = tracked.filter((p) => levelOf(p) === "low").length;
  const outCount = tracked.filter((p) => levelOf(p) === "out").length;
  const totalValue = [...stock.value.values()].reduce((a, b) => a + b, 0);

  const columns: Column<Product>[] = [
    { key: "code", header: "Code", sortValue: (p) => p.code, cell: (p) => <span className="font-mono text-[12px] text-fg-muted">{p.code}</span>, width: "120px" },
    {
      key: "name",
      header: "Product",
      sortValue: (p) => p.name,
      cell: (p) => (
        <div className="min-w-[180px]">
          <div className="font-medium text-fg">{p.name}</div>
          <div className="text-[12px] text-fg-muted">{p.category?.name}</div>
        </div>
      ),
    },
    { key: "unit", header: "Unit", cell: (p) => <span className="text-fg-muted">{p.base_unit?.code}</span>, hideBelow: "lg" },
    { key: "cost", header: "Std. cost", align: "right", sortValue: (p) => num(p.standard_cost), cell: (p) => amount(num(p.standard_cost)), hideBelow: "md" },
    ...(can("pricing.view")
      ? [
          {
            key: "price",
            header: "Selling price",
            align: "right" as const,
            sortValue: (p: Product) => priceOf.get(p.id) ?? -1,
            cell: (p: Product) => (priceOf.has(p.id) ? amount(priceOf.get(p.id)!) : <span className="text-fg-subtle">Not priced</span>),
            hideBelow: "md" as const,
          },
        ]
      : []),
    ...(showStock
      ? [
          {
            key: "stock",
            header: "On hand",
            align: "right" as const,
            sortValue: (p: Product) => stock.onHand.get(p.id) ?? 0,
            cell: (p: Product) =>
              p.is_stock_tracked ? (
                <div className="flex items-center justify-end gap-2">
                  <span className="tnum">{qty(stock.onHand.get(p.id) ?? 0)}</span>
                  {levelOf(p) !== "ok" && <StockLevelBadge level={levelOf(p)} />}
                </div>
              ) : (
                <span className="text-fg-subtle">Not tracked</span>
              ),
          },
        ]
      : []),
    { key: "status", header: "Status", sortValue: (p) => p.status, cell: (p) => <StatusBadge status={p.status} />, hideBelow: "sm" },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (p) =>
        can("master_data.products.update") ? (
          <Button
            size="sm"
            variant="ghost"
            icon={Pencil}
            onClick={(e) => {
              e.stopPropagation();
              setEditing(p);
              setFormOpen(true);
            }}
            aria-label={`Edit ${p.name}`}
          >
            <span className="hidden xl:inline">Edit</span>
          </Button>
        ) : null,
    },
  ];

  const exportCsv = () =>
    downloadCsv(
      "products.csv",
      ["Code", "Name", "Category", "Type", "Unit", "Standard cost", "Selling price", "Reorder level", "On hand", "Status"],
      rows.map((p) => [
        p.code,
        p.name,
        p.category?.name ?? "",
        label(p.product_type),
        p.base_unit?.code ?? "",
        p.standard_cost,
        priceOf.has(p.id) ? priceOf.get(p.id)!.toFixed(2) : "",
        p.reorder_level,
        showStock ? (stock.onHand.get(p.id) ?? 0).toString() : "",
        p.status,
      ]),
    );

  const toggleStatus = async () => {
    if (!viewing) return;
    const action = viewing.status === "active" ? "deactivate" : "activate";
    try {
      await api.post(`${PATHS.products}/${viewing.id}/${action}`);
      invalidate(PATHS.products);
      toast.success(action === "activate" ? "Product activated" : "Product deactivated", viewing.name);
    } catch (err) {
      toast.error("Status not changed", errorMessage(err));
    } finally {
      setConfirmStatus(false);
    }
  };

  const viewingCost = viewing ? num(viewing.standard_cost) : 0;
  const viewingPrice = viewing ? priceOf.get(viewing.id) : undefined;
  const viewingBalances = viewing ? (balances.data ?? []).filter((b) => b.product_id === viewing.id) : [];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Master Data" }, { label: "Products" }]}
        title="Products"
        description="Item master, costing, selling prices and stock levels."
        actions={
          <>
            <Button icon={Download} onClick={exportCsv} disabled={!rows.length}>
              Export CSV
            </Button>
            {can("master_data.products.create") && (
              <Button icon={FileUp} onClick={() => setImportOpen(true)}>
                Import Excel
              </Button>
            )}
            {can("master_data.products.create") && (
              <Button
                variant="primary"
                icon={Plus}
                onClick={() => {
                  setEditing(null);
                  setFormOpen(true);
                }}
              >
                Add product
              </Button>
            )}
          </>
        }
      />

      <QueryGate query={products}>
        <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
          <StatCard label="Products" value={int(all.length)} icon={Package} note={`${all.filter((p) => p.status === "active").length} active`} />
          <StatCard label="Stock value (avg. cost)" value={showStock ? moneyShort(totalValue) : "—"} icon={Wallet} tone="info" note="All warehouses" />
          <StatCard label="Low stock" value={showStock ? int(lowCount) : "—"} icon={AlertTriangle} tone={lowCount ? "warning" : "success"} note="At or below reorder level" />
          <StatCard label="Out of stock" value={showStock ? int(outCount) : "—"} icon={PackageX} tone={outCount ? "danger" : "success"} note="Tracked, active products" />
        </div>

        <Card>
          <Toolbar right={<span className="tnum">{rows.length} of {all.length} products</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search name, code, barcode…" className="sm:w-72" label="Search products" />
            <Select aria-label="Filter by category" value={category} onChange={(e) => setCategory(e.target.value)} className="sm:w-44">
              <option value="">All categories</option>
              {categories.data?.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
            {showStock && (
              <Select aria-label="Filter by stock level" value={level} onChange={(e) => setLevel(e.target.value)} className="sm:w-36">
                <option value="">Any stock level</option>
                <option value="ok">In stock</option>
                <option value="low">Low</option>
                <option value="out">Out of stock</option>
              </Select>
            )}
            <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
              <option value="">Any status</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </Select>
            {filtersOn && (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setQ("");
                  setCategory("");
                  setLevel("");
                  setStatus("");
                }}
              >
                Clear filters
              </Button>
            )}
          </Toolbar>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(p) => p.id}
            onRowClick={(p) => setViewId(p.id)}
            initialSort={{ key: "name", dir: "asc" }}
            caption="Products"
            empty={
              <EmptyState
                icon={Boxes}
                title={filtersOn ? "No products match these filters" : "No products yet"}
                description={filtersOn ? "Try a different search term or clear the filters." : "Add products to start receiving and selling stock."}
              />
            }
          />
        </Card>
      </QueryGate>

      <ProductFormDialog open={formOpen} product={editing} onClose={() => setFormOpen(false)} onSaved={(p) => !editing && setViewId(p.id)} />
      <ImportDialog
        open={importOpen}
        onClose={() => setImportOpen(false)}
        title="Import products"
        entity="products"
        path={PATHS.products}
        columns={IMPORT_COLUMNS}
        notes={IMPORT_NOTES}
        onImported={() => invalidate(PATHS.products)}
      />

      <Drawer
        open={!!viewing}
        onClose={() => setViewId(null)}
        subtitle={viewing?.code}
        title={viewing?.name}
        badges={
          viewing && (
            <>
              <StatusBadge status={viewing.status} />
              {viewing.category && <Badge>{viewing.category.name}</Badge>}
              {showStock && viewing.is_stock_tracked && <StockLevelBadge level={levelOf(viewing)} />}
            </>
          )
        }
        footer={
          viewing &&
          can("master_data.products.update") && (
            <>
              {can("master_data.products.deactivate") && (
                <Button icon={Power} className="mr-auto" onClick={() => setConfirmStatus(true)}>
                  {viewing.status === "active" ? "Deactivate" : "Activate"}
                </Button>
              )}
              <Button
                variant="primary"
                icon={Pencil}
                onClick={() => {
                  setEditing(viewing);
                  setFormOpen(true);
                }}
              >
                Edit
              </Button>
            </>
          )
        }
      >
        {viewing && (
          <div className="space-y-6">
            <section>
              <h3 className="eyebrow mb-1">Details</h3>
              <DetailList
                items={[
                  ["Type", label(viewing.product_type)],
                  ["Base unit", viewing.base_unit ? `${viewing.base_unit.name} (${viewing.base_unit.code})` : "—"],
                  ["Barcode", viewing.barcode || "—"],
                  ["Tax category", viewing.tax_category?.name ?? "Default"],
                  ["Standard cost", money(viewingCost)],
                  ["Selling price", viewingPrice !== undefined ? money(viewingPrice) : "Not priced"],
                  ["Margin on cost", viewingPrice !== undefined && viewingPrice > 0 ? pct(((viewingPrice - viewingCost) / viewingPrice) * 100, 1) : "—"],
                  ["Reorder level", qty(num(viewing.reorder_level))],
                  ["Negative billing limit", qty(num(viewing.negative_stock_limit))],
                  ["Flags", [viewing.is_sellable && "Sellable", viewing.is_purchasable && "Purchasable", viewing.is_stock_tracked && "Stock tracked"].filter(Boolean).join(" · ") || "—"],
                ]}
              />
              {viewing.description && <p className="mt-2 rounded-lg bg-surface-2 p-3 text-[13px] text-fg-muted">{viewing.description}</p>}
            </section>

            {showStock && viewing.is_stock_tracked && (
              <section>
                <h3 className="eyebrow mb-2">Stock by warehouse</h3>
                {viewingBalances.length === 0 ? (
                  <p className="rounded-lg border border-dashed border-border p-4 text-center text-[13px] text-fg-muted">No stock recorded yet.</p>
                ) : (
                  <ul className="divide-y divide-border rounded-lg border border-border text-[13px]">
                    {viewingBalances.map((b) => (
                      <li key={b.warehouse_id} className="flex items-center justify-between px-3 py-2">
                        <span>{b.warehouse_name}</span>
                        <span className="tnum">
                          {qty(num(b.quantity))} {b.unit} · <span className="text-fg-muted">{amount(num(b.total_value))}</span>
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
              </section>
            )}

            {showStock && viewing.is_stock_tracked && (
              <section>
                <h3 className="eyebrow mb-2">Latest stock movements</h3>
                {movements.loading ? (
                  <p className="p-4 text-center text-[13px] text-fg-muted">Loading movements…</p>
                ) : !movements.data?.length ? (
                  <p className="rounded-lg border border-dashed border-border p-4 text-center text-[13px] text-fg-muted">No movements recorded.</p>
                ) : (
                  <ul className="divide-y divide-border rounded-lg border border-border text-[13px]">
                    {movements.data.map((m) => (
                      <li key={m.id} className="flex items-center justify-between gap-3 px-3 py-2">
                        <div>
                          <div className="text-fg">{label(m.movement_type)}</div>
                          <div className="text-[12px] text-fg-muted">
                            {date(m.movement_date)} · {m.warehouse_code} · <span className="font-mono">{m.source_reference}</span>
                          </div>
                        </div>
                        <div className={`tnum font-medium ${num(m.quantity) < 0 ? "text-danger" : "text-success"}`}>
                          {num(m.quantity) > 0 ? "+" : ""}
                          {qty(num(m.quantity))}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </section>
            )}
          </div>
        )}
      </Drawer>

      <ConfirmDialog
        open={confirmStatus && !!viewing}
        onCancel={() => setConfirmStatus(false)}
        onConfirm={() => void toggleStatus()}
        title={viewing?.status === "active" ? "Deactivate product?" : "Activate product?"}
        confirmLabel={viewing?.status === "active" ? "Deactivate" : "Activate"}
        message={
          viewing?.status === "active"
            ? "Inactive products stay in history but cannot be added to new documents."
            : "The product will be available again on new documents."
        }
      />
    </>
  );
}

