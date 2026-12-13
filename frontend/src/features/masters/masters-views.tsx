"use client";

import { Car, Ruler, Tags, Truck, UserCheck, Warehouse as WarehouseIcon } from "lucide-react";
import Link from "next/link";
import { useMemo } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { StatCard } from "@/components/ui/page";
import { useQuery } from "@/lib/api/query";
import { api } from "@/lib/api/client";
import {
  PATHS,
  useBalances,
  useBranches,
  useCategories,
  usePaymentTerms,
  useProducts,
  useReps,
  useSuppliers,
  useTaxCategories,
  useUnits,
  useVehicles,
  useWarehouses,
} from "@/lib/api/resources";
import type { GoodsReceivedNote, ProductCategory, SalesRepresentative, Supplier, UnitOfMeasure, Vehicle, Warehouse } from "@/lib/api/types";
import { addDays, amount, date, int, label, money, moneyShort, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import type { MasterField } from "./master-form";
import { MasterList } from "./master-list";

const activeOf = (isActive: boolean) => (isActive ? "active" : "inactive");

/** Select options from records with an id, name and optional code. */
const optionsOf = (rows: { id: string; name: string | null; code?: string | null }[] | undefined) =>
  (rows ?? []).map((r) => ({ value: r.id, label: r.code ? `${r.name ?? ""} (${r.code})` : r.name ?? "" }));

const str = (v: string | number | null | undefined) => (v == null ? "" : String(v));

const WAREHOUSE_TYPES = ["general", "raw_material", "work_in_progress", "packing", "finished_goods", "damaged", "returns", "vehicle"];
const VEHICLE_TYPES = ["lorry", "van", "truck", "three_wheeler", "motorcycle", "car"];
const OWNERSHIP = ["owned", "leased", "hired"];

/** Fixed list plus any value already in use, so editing never drops an unknown value. */
const codeOptions = (codes: string[], used: (string | null | undefined)[] = []) =>
  [...new Set([...codes, ...used.filter((x): x is string => Boolean(x))])].map((c) => ({ value: c, label: label(c) }));

export function CategoriesView() {
  const categories = useCategories();
  const products = useProducts();
  const { can } = useSession();
  const balances = useBalances(can("inventory.view"));
  const categoryFields: MasterField[] = [
    { key: "code", label: "Code", autoCode: true },
    { key: "name", label: "Name", required: true },
    { key: "parent_id", label: "Parent category", type: "select", options: optionsOf(categories.data), wide: true },
    { key: "description", label: "Description", type: "textarea" },
  ];

  const stats = useMemo(() => {
    const valueByProduct = new Map<string, number>();
    for (const b of balances.data ?? []) valueByProduct.set(b.product_id, (valueByProduct.get(b.product_id) ?? 0) + num(b.total_value));
    const m = new Map<string, { count: number; value: number }>();
    for (const p of products.data ?? []) {
      if (!p.category) continue;
      const r = m.get(p.category.id) ?? { count: 0, value: 0 };
      r.count++;
      r.value += valueByProduct.get(p.id) ?? 0;
      m.set(p.category.id, r);
    }
    return m;
  }, [products.data, balances.data]);

  return (
    <MasterList<ProductCategory>
      title="Categories"
      description="Product groupings used for reporting, pricing and posting accounts."
      icon={Tags}
      query={categories}
      manage={{
        permission: "master_data.categories.manage",
        path: PATHS.categories,
        noun: "Category",
        fields: categoryFields,
        values: (c) => ({ code: c.code, name: c.name, parent_id: c.parent?.id ?? "", description: str(c.description) }),
        isActive: (c) => c.is_active,
        nameOf: (c) => c.name,
      }}
      rows={categories.data ?? []}
      statusOf={(c) => activeOf(c.is_active)}
      searchText={(c) => `${c.code} ${c.name} ${c.description ?? ""}`}
      searchPlaceholder="Search categories…"
      initialSort={{ key: "name", dir: "asc" }}
      columns={[
        { key: "code", header: "Code", sortValue: (c) => c.code, cell: (c) => <span className="font-mono text-[12px] text-fg-muted">{c.code}</span>, width: "110px" },
        { key: "name", header: "Category", sortValue: (c) => c.name, cell: (c) => <span className="font-medium">{c.name}</span> },
        { key: "parent", header: "Parent", cell: (c) => <span className="text-fg-muted">{c.parent?.name ?? "—"}</span>, hideBelow: "md" },
        { key: "count", header: "Products", align: "right", sortValue: (c) => stats.get(c.id)?.count ?? 0, cell: (c) => int(stats.get(c.id)?.count ?? 0) },
        ...(can("inventory.view")
          ? [{ key: "value", header: "Stock value (LKR)", align: "right" as const, sortValue: (c: ProductCategory) => stats.get(c.id)?.value ?? 0, cell: (c: ProductCategory) => amount(stats.get(c.id)?.value ?? 0), hideBelow: "sm" as const }]
          : []),
        { key: "status", header: "Status", cell: (c) => <StatusBadge status={activeOf(c.is_active)} /> },
      ]}
      detailTitle={(c) => c.name}
      detailSubtitle={(c) => c.code}
      detailBadges={(c) => <StatusBadge status={activeOf(c.is_active)} />}
      detail={(c) => ({
        items: [
          ["Description", c.description || "—"],
          ["Parent category", c.parent?.name ?? "—"],
          ["Products", int(stats.get(c.id)?.count ?? 0)],
          ...(can("inventory.view") ? ([["Stock value (avg. cost)", money(stats.get(c.id)?.value ?? 0)]] as [string, string][]) : []),
        ],
        extra: (
          <div>
            <h3 className="eyebrow mb-2">Products in this category</h3>
            <ul className="divide-y divide-border rounded-lg border border-border text-[13px]">
              {(products.data ?? [])
                .filter((p) => p.category?.id === c.id)
                .map((p) => (
                  <li key={p.id} className="flex justify-between gap-3 px-3 py-2">
                    <span className="truncate">{p.name}</span>
                    <span className="shrink-0 font-mono text-[12px] text-fg-muted">{p.code}</span>
                  </li>
                ))}
            </ul>
            <Link href="/products" className="mt-2 inline-block text-[13px] font-medium text-accent hover:underline">
              Manage products
            </Link>
          </div>
        ),
      })}
    />
  );
}

export function SuppliersView() {
  const suppliers = useSuppliers();
  const { can } = useSession();
  const grns = useQuery(can("purchasing.view") ? `${PATHS.grns}:posted-recent` : null, async () => {
    const res = await api.get<{ data: GoodsReceivedNote[] }>(PATHS.grns, { status: "posted", per_page: 100 });
    return res.data;
  });
  const purchases = useMemo(() => {
    const m = new Map<string, { count: number; total: number; last: string }>();
    for (const g of grns.data ?? []) {
      if (!g.supplier) continue;
      const r = m.get(g.supplier.id) ?? { count: 0, total: 0, last: "" };
      r.count++;
      r.total += num(g.total_cost);
      if (g.received_date > r.last) r.last = g.received_date;
      m.set(g.supplier.id, r);
    }
    return m;
  }, [grns.data]);
  const all = suppliers.data ?? [];
  const paymentTerms = usePaymentTerms();
  const taxCategories = useTaxCategories();
  const supplierFields: MasterField[] = [
    { key: "code", label: "Code", autoCode: true },
    { key: "name", label: "Name", required: true },
    { key: "business_name", label: "Business name", wide: true },
    { key: "phone", label: "Phone" },
    { key: "email", label: "E-mail", type: "email" },
    { key: "credit_days", label: "Credit days", type: "number", omitEmpty: true, hint: "0 for cash" },
    { key: "payment_term_id", label: "Payment term", type: "select", options: optionsOf(paymentTerms.data) },
    { key: "tax_category_id", label: "Tax category", type: "select", options: optionsOf(taxCategories.data) },
    { key: "business_registration_number", label: "Business registration no." },
    { key: "vat_registration_number", label: "VAT registration no." },
    { key: "notes", label: "Notes", type: "textarea" },
  ];

  return (
    <MasterList<Supplier>
      title="Suppliers"
      description="Vendors that deliver goods against GRNs."
      icon={Truck}
      query={suppliers}
      manage={{
        permission: "master_data.suppliers.update",
        path: PATHS.suppliers,
        noun: "Supplier",
        fields: supplierFields,
        values: (x) => ({
          code: x.code,
          name: x.name,
          business_name: str(x.business_name),
          phone: str(x.phone),
          email: str(x.email),
          credit_days: str(x.credit_days),
          payment_term_id: x.payment_term?.id ?? "",
          tax_category_id: x.tax_category?.id ?? "",
          business_registration_number: str(x.business_registration_number),
          vat_registration_number: str(x.vat_registration_number),
          notes: str(x.notes),
        }),
        isActive: (x) => x.status === "active",
        nameOf: (x) => x.name,
      }}
      rows={all}
      statusOf={(x) => x.status}
      searchText={(x) => `${x.code} ${x.name} ${x.business_name ?? ""} ${x.phone ?? ""} ${x.email ?? ""}`}
      searchPlaceholder="Search suppliers…"
      initialSort={{ key: "name", dir: "asc" }}
      stats={
        <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
          <StatCard label="Suppliers" value={int(all.length)} icon={Truck} note={`${all.filter((x) => x.status === "active").length} active`} />
          {can("purchasing.view") && (
            <StatCard
              label="Recent purchases"
              value={moneyShort([...purchases.values()].reduce((a, b) => a + b.total, 0))}
              icon={Truck}
              tone="info"
              note="Last 100 posted GRNs, at cost"
            />
          )}
        </div>
      }
      columns={[
        { key: "code", header: "Code", sortValue: (x) => x.code, cell: (x) => <span className="font-mono text-[12px] text-fg-muted">{x.code}</span>, width: "100px" },
        { key: "name", header: "Supplier", sortValue: (x) => x.name, cell: (x) => <span className="font-medium">{x.name}</span> },
        {
          key: "contact",
          header: "Contact",
          cell: (x) => (
            <div>
              <div>{x.contacts?.[0]?.name ?? "—"}</div>
              <div className="text-[12px] text-fg-muted tnum">{x.phone}</div>
            </div>
          ),
          hideBelow: "md",
        },
        { key: "terms", header: "Credit days", align: "right", sortValue: (x) => x.credit_days, cell: (x) => (x.credit_days ? `${x.credit_days} days` : "Cash"), hideBelow: "lg" },
        ...(can("purchasing.view")
          ? [{ key: "total", header: "Recent purchases", align: "right" as const, sortValue: (x: Supplier) => purchases.get(x.id)?.total ?? 0, cell: (x: Supplier) => amount(purchases.get(x.id)?.total ?? 0), hideBelow: "sm" as const }]
          : []),
        { key: "status", header: "Status", cell: (x) => <StatusBadge status={x.status} /> },
      ]}
      detailTitle={(x) => x.name}
      detailSubtitle={(x) => x.code}
      detailBadges={(x) => <StatusBadge status={x.status} />}
      detail={(x) => ({
        items: [
          ["Business name", x.business_name || "—"],
          ["Contact person", x.contacts?.[0]?.name ?? "—"],
          ["Phone", x.phone || "—"],
          ["E-mail", x.email || "—"],
          ["Address", [x.addresses?.[0]?.line1, x.addresses?.[0]?.city].filter(Boolean).join(", ") || "—"],
          ["Credit days", x.credit_days ? `${x.credit_days} days` : "Cash"],
          ["Payment term", x.payment_term?.name ?? "—"],
          ["VAT registration", x.vat_registration_number || "—"],
          ...(can("purchasing.view")
            ? ([
                ["Recent GRNs", int(purchases.get(x.id)?.count ?? 0)],
                ["Last delivery", purchases.get(x.id)?.last ? date(purchases.get(x.id)!.last) : "—"],
              ] as [string, string][])
            : []),
        ],
        extra: x.notes ? <p className="rounded-lg bg-surface-2 p-3 text-[13px] text-fg-muted">{x.notes}</p> : undefined,
      })}
    />
  );
}

export function WarehousesView() {
  const warehouses = useWarehouses();
  const { can } = useSession();
  const branches = useBranches();
  const vehicles = useVehicles();
  const warehouseFields: MasterField[] = [
    { key: "code", label: "Code", autoCode: true },
    { key: "name", label: "Name", required: true },
    { key: "branch_id", label: "Branch", type: "select", required: true, options: optionsOf(branches.data) },
    {
      key: "warehouse_type",
      label: "Type",
      type: "select",
      required: true,
      options: codeOptions(WAREHOUSE_TYPES, (warehouses.data ?? []).map((w) => w.warehouse_type)),
    },
    {
      key: "vehicle_id",
      label: "Vehicle",
      type: "select",
      options: (vehicles.data ?? []).map((v) => ({ value: v.id, label: `${v.registration_number} (${v.code})` })),
      hint: "For vehicle stock locations",
    },
    { key: "address", label: "Address", type: "textarea" },
    { key: "is_sellable_stock", label: "Sellable stock", type: "checkbox" },
    { key: "allow_negative_stock", label: "Allow negative stock", type: "checkbox" },
  ];
  const balances = useBalances(can("inventory.view"));
  const stats = useMemo(() => {
    const m = new Map<string, { lines: number; value: number }>();
    for (const b of balances.data ?? []) {
      if (num(b.quantity) === 0) continue;
      const r = m.get(b.warehouse_id) ?? { lines: 0, value: 0 };
      r.lines++;
      r.value += num(b.total_value);
      m.set(b.warehouse_id, r);
    }
    return m;
  }, [balances.data]);

  return (
    <MasterList<Warehouse>
      title="Warehouses"
      description="Stock locations — main store, branch stores, depots and vehicles."
      icon={WarehouseIcon}
      query={warehouses}
      manage={{
        permission: "master_data.warehouses.manage",
        path: PATHS.warehouses,
        noun: "Warehouse",
        fields: warehouseFields,
        values: (w) => ({
          code: w.code,
          name: w.name,
          branch_id: w.branch?.id ?? "",
          warehouse_type: w.warehouse_type,
          vehicle_id: w.vehicle?.id ?? "",
          address: str(w.address),
          is_sellable_stock: w.is_sellable_stock,
          allow_negative_stock: w.allow_negative_stock,
        }),
        isActive: (w) => w.is_active,
        nameOf: (w) => w.name,
      }}
      rows={warehouses.data ?? []}
      statusOf={(w) => activeOf(w.is_active)}
      searchText={(w) => `${w.code} ${w.name} ${w.address ?? ""} ${w.branch?.name ?? ""}`}
      searchPlaceholder="Search warehouses…"
      initialSort={{ key: "code", dir: "asc" }}
      columns={[
        { key: "code", header: "Code", sortValue: (w) => w.code, cell: (w) => <span className="font-mono text-[12px] text-fg-muted">{w.code}</span>, width: "90px" },
        {
          key: "name",
          header: "Warehouse",
          sortValue: (w) => w.name,
          cell: (w) => (
            <div>
              <div className="font-medium">{w.name}</div>
              <div className="text-[12px] text-fg-muted">{w.branch?.name}</div>
            </div>
          ),
        },
        { key: "type", header: "Type", cell: (w) => <Badge>{label(w.warehouse_type)}</Badge>, hideBelow: "md" },
        ...(can("inventory.view")
          ? [
              { key: "lines", header: "Products in stock", align: "right" as const, sortValue: (w: Warehouse) => stats.get(w.id)?.lines ?? 0, cell: (w: Warehouse) => int(stats.get(w.id)?.lines ?? 0), hideBelow: "sm" as const },
              { key: "value", header: "Stock value (LKR)", align: "right" as const, sortValue: (w: Warehouse) => stats.get(w.id)?.value ?? 0, cell: (w: Warehouse) => amount(stats.get(w.id)?.value ?? 0) },
            ]
          : []),
        { key: "status", header: "Status", cell: (w) => <StatusBadge status={activeOf(w.is_active)} /> },
      ]}
      detailTitle={(w) => w.name}
      detailSubtitle={(w) => w.code}
      detailBadges={(w) => (
        <>
          <StatusBadge status={activeOf(w.is_active)} />
          <Badge>{label(w.warehouse_type)}</Badge>
        </>
      )}
      detail={(w) => ({
        items: [
          ["Branch", w.branch?.name ?? "—"],
          ["Address", w.address || "—"],
          ["Vehicle", w.vehicle ? `${w.vehicle.registration_number} (${w.vehicle.code})` : "—"],
          ["Sellable stock", w.is_sellable_stock ? "Yes" : "No"],
          ["Negative stock allowed", w.allow_negative_stock ? "Yes" : "No"],
          ...(can("inventory.view")
            ? ([
                ["Products in stock", int(stats.get(w.id)?.lines ?? 0)],
                ["Stock value (avg. cost)", money(stats.get(w.id)?.value ?? 0)],
              ] as [string, string][])
            : []),
        ],
        extra: can("inventory.view") ? (
          <Link href="/inventory/by-warehouse" className="text-[13px] font-medium text-accent hover:underline">
            View stock in this warehouse
          </Link>
        ) : undefined,
      })}
    />
  );
}

function expiryTone(iso: string | null, today: string | null): "danger" | "warning" | "neutral" {
  if (!iso || !today) return "neutral";
  if (iso < today) return "danger";
  if (iso <= addDays(today, 30)) return "warning";
  return "neutral";
}

export function VehiclesView() {
  const vehicles = useVehicles();
  const today = useToday();
  const branches = useBranches();
  const vehicleFields: MasterField[] = [
    { key: "code", label: "Code", autoCode: true },
    { key: "registration_number", label: "Registration number", required: true },
    { key: "branch_id", label: "Branch", type: "select", required: true, options: optionsOf(branches.data) },
    {
      key: "vehicle_type",
      label: "Type",
      type: "select",
      required: true,
      options: codeOptions(VEHICLE_TYPES, (vehicles.data ?? []).map((v) => v.vehicle_type)),
    },
    { key: "make", label: "Make" },
    { key: "model", label: "Model" },
    { key: "manufacture_year", label: "Year", type: "number" },
    { key: "load_capacity_kg", label: "Load capacity (kg)", type: "number" },
    {
      key: "ownership",
      label: "Ownership",
      type: "select",
      omitEmpty: true,
      options: codeOptions(OWNERSHIP, (vehicles.data ?? []).map((v) => v.ownership)),
    },
    { key: "current_odometer_km", label: "Odometer (km)", type: "number" },
    { key: "revenue_licence_expiry", label: "Revenue licence expiry", type: "date" },
    { key: "insurance_expiry", label: "Insurance expiry", type: "date" },
    { key: "emission_test_expiry", label: "Emission test expiry", type: "date" },
  ];
  return (
    <MasterList<Vehicle>
      title="Vehicles"
      description="Distribution fleet, documents and current assignments."
      icon={Car}
      query={vehicles}
      manage={{
        permission: "master_data.vehicles.manage",
        path: PATHS.vehicles,
        noun: "Vehicle",
        fields: vehicleFields,
        values: (v) => ({
          code: v.code,
          registration_number: v.registration_number,
          branch_id: v.branch?.id ?? "",
          vehicle_type: v.vehicle_type,
          make: str(v.make),
          model: str(v.model),
          manufacture_year: str(v.manufacture_year),
          load_capacity_kg: str(v.load_capacity_kg),
          ownership: str(v.ownership),
          current_odometer_km: str(v.current_odometer_km),
          revenue_licence_expiry: str(v.revenue_licence_expiry),
          insurance_expiry: str(v.insurance_expiry),
          emission_test_expiry: str(v.emission_test_expiry),
        }),
        isActive: (v) => v.status === "active",
        nameOf: (v) => v.registration_number,
      }}
      rows={vehicles.data ?? []}
      statusOf={(v) => v.status}
      searchText={(v) => `${v.code} ${v.registration_number} ${v.make ?? ""} ${v.model ?? ""} ${v.current_assignment?.driver_name ?? ""}`}
      searchPlaceholder="Search registration, make, driver…"
      initialSort={{ key: "reg", dir: "asc" }}
      columns={[
        { key: "reg", header: "Registration", sortValue: (v) => v.registration_number, cell: (v) => <span className="font-mono text-[12px]">{v.registration_number}</span> },
        {
          key: "type",
          header: "Vehicle",
          cell: (v) => (
            <div>
              <div className="font-medium">{[v.make, v.model].filter(Boolean).join(" ") || label(v.vehicle_type)}</div>
              <div className="text-[12px] text-fg-muted">{label(v.vehicle_type)}</div>
            </div>
          ),
        },
        { key: "driver", header: "Driver", cell: (v) => v.current_assignment?.driver_name ?? <span className="text-fg-subtle">—</span>, hideBelow: "md" },
        { key: "rep", header: "Sales rep", cell: (v) => v.current_assignment?.sales_representative?.name ?? <span className="text-fg-subtle">—</span>, hideBelow: "lg" },
        {
          key: "ins",
          header: "Insurance expiry",
          sortValue: (v) => v.insurance_expiry ?? "",
          cell: (v) => (v.insurance_expiry ? <Badge tone={expiryTone(v.insurance_expiry, today)}>{date(v.insurance_expiry)}</Badge> : "—"),
          hideBelow: "sm",
        },
        { key: "status", header: "Status", cell: (v) => <StatusBadge status={v.status} /> },
      ]}
      detailTitle={(v) => v.registration_number}
      detailSubtitle={(v) => v.code}
      detailBadges={(v) => <StatusBadge status={v.status} />}
      detail={(v) => ({
        items: [
          ["Type", label(v.vehicle_type)],
          ["Make / model", [v.make, v.model].filter(Boolean).join(" ") || "—"],
          ["Year", v.manufacture_year ?? "—"],
          ["Load capacity", v.load_capacity_kg ? `${qty(num(v.load_capacity_kg))} kg` : "—"],
          ["Ownership", label(v.ownership) || "—"],
          ["Revenue licence expiry", date(v.revenue_licence_expiry) || "—"],
          ["Insurance expiry", date(v.insurance_expiry) || "—"],
          ["Emission test expiry", date(v.emission_test_expiry) || "—"],
          ["Odometer", v.current_odometer_km != null ? `${int(v.current_odometer_km)} km` : "—"],
          ["Driver", v.current_assignment?.driver_name ?? "—"],
          ["Sales rep", v.current_assignment?.sales_representative?.name ?? "—"],
          ["Route", v.current_assignment?.sales_route?.name ?? "—"],
          ["Vehicle stock location", v.warehouse?.name ?? "—"],
        ],
      })}
    />
  );
}

export function SalesRepsView() {
  const reps = useReps();
  const { can } = useSession();
  const today = useToday();
  const monthStart = today ? `${today.slice(0, 8)}01` : null;
  const summary = useQuery(today && can("reports.sales.view") ? `${PATHS.reports}:sales-by-rep:${monthStart}:${today}` : null, async () => {
    const res = await api.get<{ data: { rows: { group_key: string | null; group_label: string | null; invoice_count: number; gross_sales: string }[] } }>(
      "reports/sales-summary",
      { date_from: monthStart, date_to: today, group_by: "sales_representative" },
    );
    return res.data.rows;
  });
  const mtd = useMemo(() => new Map((summary.data ?? []).map((r) => [r.group_key ?? "", { count: r.invoice_count, total: num(r.gross_sales) }])), [summary.data]);
  const all = reps.data ?? [];
  const branches = useBranches();
  const repFields: MasterField[] = [
    { key: "code", label: "Code", autoCode: true },
    { key: "name", label: "Name", required: true },
    { key: "branch_id", label: "Branch", type: "select", required: true, options: optionsOf(branches.data) },
    { key: "phone", label: "Phone" },
    { key: "nic_number", label: "NIC number" },
    { key: "joined_on", label: "Joined on", type: "date" },
    { key: "cash_holding_limit", label: "Cash holding limit (LKR)", type: "number", omitEmpty: true },
  ];

  return (
    <MasterList<SalesRepresentative>
      title="Sales Representatives"
      description="Field sales team and month-to-date sales."
      icon={UserCheck}
      query={reps}
      manage={{
        permission: "master_data.representatives.manage",
        path: PATHS.reps,
        noun: "Sales representative",
        fields: repFields,
        values: (r) => ({
          code: r.code,
          name: r.name,
          branch_id: r.branch?.id ?? "",
          phone: str(r.phone),
          nic_number: str(r.nic_number),
          joined_on: str(r.joined_on),
          cash_holding_limit: str(r.cash_holding_limit),
        }),
        isActive: (r) => r.status === "active",
        nameOf: (r) => r.name,
      }}
      rows={all}
      statusOf={(r) => r.status}
      searchText={(r) => `${r.code} ${r.name} ${r.phone ?? ""}`}
      searchPlaceholder="Search representatives…"
      initialSort={{ key: "name", dir: "asc" }}
      columns={[
        { key: "code", header: "Code", sortValue: (r) => r.code, cell: (r) => <span className="font-mono text-[12px] text-fg-muted">{r.code}</span>, width: "90px" },
        { key: "name", header: "Representative", sortValue: (r) => r.name, cell: (r) => <span className="font-medium">{r.name}</span> },
        { key: "phone", header: "Phone", cell: (r) => <span className="tnum">{r.phone || "—"}</span>, hideBelow: "md" },
        { key: "branch", header: "Branch", cell: (r) => r.branch?.name ?? "—", hideBelow: "lg" },
        ...(can("reports.sales.view")
          ? [
              {
                key: "mtd",
                header: "Sales this month",
                align: "right" as const,
                sortValue: (r: SalesRepresentative) => mtd.get(r.code)?.total ?? 0,
                cell: (r: SalesRepresentative) => amount(mtd.get(r.code)?.total ?? 0),
              },
            ]
          : []),
        { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
      ]}
      detailTitle={(r) => r.name}
      detailSubtitle={(r) => r.code}
      detailBadges={(r) => <StatusBadge status={r.status} />}
      detail={(r) => ({
        items: [
          ["Phone", r.phone || "—"],
          ["Branch", r.branch?.name ?? "—"],
          ["System user", r.user ? `${r.user.name} (${r.user.username})` : "Not linked"],
          ["Joined", date(r.joined_on) || "—"],
          ["Cash holding limit", r.cash_holding_limit ? money(num(r.cash_holding_limit)) : "—"],
          ...(can("reports.sales.view")
            ? ([
                ["Invoices this month", int(mtd.get(r.code)?.count ?? 0)],
                ["Sales this month", money(mtd.get(r.code)?.total ?? 0)],
              ] as [string, string][])
            : []),
        ],
      })}
    />
  );
}

export function UnitsView() {
  const units = useUnits();
  const products = useProducts();
  const unitFields: MasterField[] = [
    { key: "code", label: "Code", required: true, hint: "Letters, digits, dot, dash or underscore, e.g. KG or BTL-1L" },
    { key: "name", label: "Name", required: true },
    { key: "uom_category", label: "Category", required: true, hint: "Lower case, e.g. weight, volume, count" },
    { key: "ratio_to_category_base", label: "Ratio to category base", type: "number", required: true, hint: "How many base units one of this unit holds; 1 for the base unit" },
    { key: "decimal_places", label: "Decimal places", type: "number", hint: "0 to 4" },
    { key: "is_category_base", label: "Base unit of its category", type: "checkbox" },
    { key: "description", label: "Description", type: "textarea" },
  ];

  const productCount = useMemo(() => {
    const m = new Map<string, number>();
    for (const p of products.data ?? []) {
      if (p.base_unit) m.set(p.base_unit.id, (m.get(p.base_unit.id) ?? 0) + 1);
    }
    return m;
  }, [products.data]);

  return (
    <MasterList<UnitOfMeasure>
      title="Units of Measure"
      description="Units products are stocked and sold in, grouped by category with a conversion ratio to the category's base unit."
      icon={Ruler}
      query={units}
      manage={{
        permission: "master_data.units.manage",
        path: PATHS.units,
        noun: "Unit",
        fields: unitFields,
        values: (u) => ({
          code: u.code,
          name: u.name,
          uom_category: str(u.uom_category),
          ratio_to_category_base: str(u.ratio_to_category_base),
          decimal_places: str(u.decimal_places),
          is_category_base: Boolean(u.is_category_base),
          description: str(u.description),
        }),
        isActive: (u) => u.is_active,
        nameOf: (u) => u.name,
      }}
      rows={units.data ?? []}
      statusOf={(u) => activeOf(u.is_active)}
      searchText={(u) => `${u.code} ${u.name} ${u.uom_category ?? ""}`}
      searchPlaceholder="Search units…"
      initialSort={{ key: "code", dir: "asc" }}
      columns={[
        { key: "code", header: "Code", sortValue: (u) => u.code, cell: (u) => <span className="font-mono text-[12px] text-fg-muted">{u.code}</span>, width: "110px" },
        { key: "name", header: "Unit", sortValue: (u) => u.name, cell: (u) => <span className="font-medium">{u.name}</span> },
        { key: "category", header: "Category", sortValue: (u) => u.uom_category ?? "", cell: (u) => label(u.uom_category ?? "—"), hideBelow: "sm" },
        {
          key: "ratio",
          header: "Ratio to base",
          align: "right",
          sortValue: (u) => num(u.ratio_to_category_base ?? "0"),
          cell: (u) => (u.is_category_base ? <Badge>Base</Badge> : <span className="tnum">{str(u.ratio_to_category_base)}</span>),
          hideBelow: "md",
        },
        { key: "decimals", header: "Decimals", align: "right", sortValue: (u) => u.decimal_places, cell: (u) => int(u.decimal_places), hideBelow: "md" },
        { key: "products", header: "Products", align: "right", sortValue: (u) => productCount.get(u.id) ?? 0, cell: (u) => int(productCount.get(u.id) ?? 0) },
        { key: "status", header: "Status", cell: (u) => <StatusBadge status={activeOf(u.is_active)} /> },
      ]}
      detailTitle={(u) => u.name}
      detailSubtitle={(u) => u.code}
      detailBadges={(u) => <StatusBadge status={activeOf(u.is_active)} />}
      detail={(u) => ({
        items: [
          ["Category", label(u.uom_category ?? "—")],
          ["Ratio to category base", u.is_category_base ? "Base unit (1)" : str(u.ratio_to_category_base)],
          ["Decimal places", int(u.decimal_places)],
          ["Products using it as base unit", int(productCount.get(u.id) ?? 0)],
          ["Description", u.description || "—"],
        ],
      })}
    />
  );
}
