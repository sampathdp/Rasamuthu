"use client";

import { AlertTriangle, Boxes, ClipboardList, PackageX, Truck } from "lucide-react";
import { useState } from "react";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput } from "@/components/ui/form";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { StockDashboard, StockDashboardVehicle } from "@/lib/api/types";
import { amount, int, num, qty } from "@/lib/format";
import { useToday } from "@/lib/use-today";

export function VehicleStockDashboard() {
  const today = useToday();
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const start = from || today || "";
  const end = to || start;
  const query = useQuery<StockDashboard>(start ? `${PATHS.stockDashboard}:${start}:${end}` : null, async () => (await api.get<{ data: StockDashboard }>(PATHS.stockDashboard, { date_from: start, date_to: end })).data);
  const d = query.data;

  const columns: Column<StockDashboardVehicle>[] = [
    {
      key: "vehicle",
      header: "Vehicle / representative",
      sortValue: (r) => r.vehicle.registration_number,
      cell: (r) => (
        <div className="min-w-[170px]">
          <div className="font-medium">{r.vehicle.registration_number}</div>
          <div className="text-[12px] text-fg-muted">{r.sales_representative?.name ?? "No representative"}</div>
        </div>
      ),
    },
    { key: "remaining", header: "Remaining stock", align: "right", sortValue: (r) => num(r.remaining_quantity), cell: (r) => <span className="font-medium">{qty(num(r.remaining_quantity))}</span> },
    { key: "loaded", header: "Loaded", align: "right", sortValue: (r) => num(r.loaded_quantity), cell: (r) => qty(num(r.loaded_quantity)), hideBelow: "md" },
    { key: "sold", header: "Sold", align: "right", sortValue: (r) => num(r.sold_quantity), cell: (r) => qty(num(r.sold_quantity)), hideBelow: "sm" },
    { key: "returned", header: "Returned", align: "right", sortValue: (r) => num(r.returned_quantity), cell: (r) => qty(num(r.returned_quantity)), hideBelow: "lg" },
    { key: "damaged", header: "Damaged", align: "right", sortValue: (r) => num(r.damaged_quantity), cell: (r) => qty(num(r.damaged_quantity)), hideBelow: "lg" },
    { key: "invoices", header: "Invoices", align: "right", sortValue: (r) => r.invoice_count, cell: (r) => int(r.invoice_count), hideBelow: "md" },
    { key: "sales", header: "Sales (LKR)", align: "right", sortValue: (r) => num(r.sales_total), cell: (r) => <span className="font-medium">{amount(num(r.sales_total))}</span> },
    ...(d?.vehicles.some((v) => v.stock_value !== undefined)
      ? [{ key: "value", header: "Stock value (LKR)", align: "right" as const, sortValue: (r: StockDashboardVehicle) => num(r.stock_value), cell: (r: StockDashboardVehicle) => amount(num(r.stock_value)), hideBelow: "lg" as const }]
      : []),
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Vehicle Stock" }]}
        title="Vehicle Stock"
        description="Main warehouse stock against the stock carried by each sales vehicle, with the period's loads, sales, returns and damaged goods."
      />

      <QueryGate query={query}>
        {d && (
          <>
            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
              <StatCard label="Main warehouse stock" value={qty(num(d.main.total_quantity))} icon={Boxes} tone="info" note={`${int(d.main.product_lines)} product lines`} />
              <StatCard label="Stock on vehicles" value={qty(d.vehicles.reduce((a, v) => a + num(v.remaining_quantity), 0))} icon={Truck} tone="accent" note={`${int(d.vehicles.length)} vehicles`} />
              <StatCard label="Sheets in period" value={int(d.transfers.sheet_count)} icon={ClipboardList} tone="success" note={`${d.transfers.by_type.load} loads · ${d.transfers.by_type.return} returns · ${d.transfers.by_type.damage} damaged`} />
              <StatCard label="Damaged stock held" value={qty(num(d.damaged_stock.total_quantity))} icon={PackageX} tone={num(d.damaged_stock.total_quantity) > 0 ? "warning" : "success"} note="In damaged-stock warehouses" />
            </div>

            <Card>
              <Toolbar right={<span className="tnum">{d.vehicles.length} vehicles</span>}>
                <div className="flex items-center gap-1.5">
                  <DateInput aria-label="From date" value={start} max={today ?? undefined} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
                  <span className="text-fg-subtle">–</span>
                  <DateInput aria-label="To date" value={end} max={today ?? undefined} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
                </div>
              </Toolbar>
              <DataTable
                rows={d.vehicles}
                columns={columns}
                rowKey={(r) => r.vehicle.id}
                initialSort={{ key: "remaining", dir: "desc" }}
                caption="Stock per vehicle"
                empty={<EmptyState icon={AlertTriangle} title="No vehicles yet" description="Add a vehicle under Master Data to give it a stock account." />}
              />
            </Card>

            <Card className="mt-5">
              <div className="border-b border-border px-4 py-3 text-[13px] font-semibold">Main stock by warehouse</div>
              <DataTable
                rows={d.main.warehouses}
                columns={[
                  { key: "name", header: "Warehouse", sortValue: (w) => w.name, cell: (w) => <span className="font-medium">{w.name}</span> },
                  { key: "lines", header: "Product lines", align: "right" as const, sortValue: (w) => w.product_lines, cell: (w) => int(w.product_lines) },
                  { key: "qty", header: "Quantity", align: "right" as const, sortValue: (w) => num(w.total_quantity), cell: (w) => qty(num(w.total_quantity)) },
                ]}
                rowKey={(w) => w.id}
                caption="Main warehouse stock"
                empty={<EmptyState icon={Boxes} title="No warehouse stock" description="Receive goods with a GRN to see stock here." />}
              />
            </Card>
          </>
        )}
      </QueryGate>
    </>
  );
}
