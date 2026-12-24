"use client";

import { FileUp } from "lucide-react";
import { useState } from "react";
import { ImportDialog, type ImportColumn } from "@/components/erp/import-dialog";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DateInput, Field, Select, Textarea } from "@/components/ui/form";
import { PageHeader } from "@/components/ui/page";
import { useToast } from "@/components/ui/toast";
import { invalidate } from "@/lib/api/query";
import { PATHS, usePriceLists, useProducts, useWarehouses } from "@/lib/api/resources";
import { amount, money, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

/** The posted stock adjustment the import answers with. */
interface Loaded {
  adjustment_number: string;
  adjustment_date: string;
  warehouse: { name: string };
  total_value?: string;
  items: { line_number: number; product: { code: string; name: string }; quantity: string; unit_cost?: string; total_cost?: string }[];
}

/** Same rule as the API: price list "RETAIL" is column "price_retail". */
const priceColumn = (code: string) => `price_${code.toLowerCase().replace(/[^a-z0-9]+/g, "_").replace(/^_|_$/g, "")}`;

const NOTES = [
  "Fill quantity and unit cost for the products you counted. Rows without a quantity are skipped.",
  "Unit cost is for one of the unit on that row.",
  "For two batches of one product, repeat the row with a different batch_reference.",
  "Price columns are optional. An empty price means the normal price list price is used.",
  "A product can be given opening stock only once per store.",
];

export function OpeningStockView() {
  const toast = useToast();
  const today = useToday();
  const { can } = useSession();
  const warehouses = useWarehouses();
  const products = useProducts();
  const priceLists = usePriceLists();
  const [warehouseId, setWarehouseId] = useState("");
  const [date, setDate] = useState("");
  const [notes, setNotes] = useState("");
  const [importing, setImporting] = useState(false);
  const [loaded, setLoaded] = useState<Loaded | null>(null);

  const stores = (warehouses.data ?? []).filter((w) => w.is_active);
  const stockDate = date || today || "";
  const priced = can("pricing.manage") ? (priceLists.data ?? []).filter((l) => l.is_active) : [];

  const columns: ImportColumn[] = [
    { header: "product_code", required: true },
    { header: "product_name", note: "for reference only" },
    { header: "unit_code", note: "empty = base unit" },
    { header: "quantity", required: true },
    { header: "unit_cost", required: true },
    { header: "batch_reference" },
    ...priced.map((l) => ({ header: priceColumn(l.code ?? ""), note: `${l.name} selling price` })),
  ];
  const templateRows = (products.data ?? [])
    .filter((p) => p.status === "active" && p.is_stock_tracked && !p.is_batch_tracked)
    .map((p) => [p.code, p.name, p.base_unit?.code ?? "", "", "", "", ...priced.map(() => "")]);

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Opening Stock" }]}
        title="Opening stock"
        description="Load the stock you already hold when you start using the system. It is booked to inventory against opening balance equity, not as production."
      />

      <Card>
        <CardHeader title="Import from Excel" description="Choose the store and the date, then upload the counted stock. Download the template in the next step: it lists your products." />
        <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Store" required>
            {(p) => (
              <Select {...p} value={warehouseId} onChange={(e) => setWarehouseId(e.target.value)}>
                <option value="">Select store…</option>
                {stores.map((w) => (
                  <option key={w.id} value={w.id}>
                    {w.name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
          <Field label="Stock date" required hint="On or before your first sales invoice">
            {(p) => <DateInput {...p} value={stockDate} max={today ?? undefined} onChange={(e) => setDate(e.target.value)} />}
          </Field>
          <Field label="Notes">{(p) => <Textarea {...p} value={notes} maxLength={1000} onChange={(e) => setNotes(e.target.value)} />}</Field>
          <div className="self-end">
            <Button variant="primary" icon={FileUp} disabled={!warehouseId || !stockDate || !products.data} onClick={() => setImporting(true)}>
              Import file
            </Button>
          </div>
        </CardBody>
      </Card>

      {loaded && (
        <Card className="mt-4">
          <CardHeader
            title={`${loaded.adjustment_number} posted`}
            description={`${loaded.items.length} lines added to ${loaded.warehouse.name}${loaded.total_value ? `, value ${money(num(loaded.total_value))}` : ""}.`}
          />
          <div className="overflow-x-auto">
            <table className="w-full text-[13px]">
              <thead>
                <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">
                  <th className="px-3 py-2">Product</th>
                  <th className="px-3 py-2 text-right">Quantity</th>
                  <th className="px-3 py-2 text-right">Unit cost</th>
                  <th className="px-3 py-2 text-right">Value</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {loaded.items.map((l) => (
                  <tr key={l.line_number}>
                    <td className="px-3 py-2">
                      {l.product.code} · {l.product.name}
                    </td>
                    <td className="tnum px-3 py-2 text-right">{qty(num(l.quantity))}</td>
                    <td className="tnum px-3 py-2 text-right">{l.unit_cost ? amount(num(l.unit_cost)) : "—"}</td>
                    <td className="tnum px-3 py-2 text-right">{l.total_cost ? amount(num(l.total_cost)) : "—"}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      <ImportDialog
        open={importing}
        onClose={() => setImporting(false)}
        title="Import opening stock"
        description="The file is posted at once and cannot be edited afterwards. If any row has a problem, nothing is imported."
        entity="opening-stock"
        path={PATHS.openingStock}
        url={`${PATHS.openingStock}/import`}
        body={{ warehouse_id: warehouseId, date: stockDate, notes: notes.trim() || null }}
        columns={columns}
        templateRows={templateRows}
        notes={NOTES}
        onImported={(data) => {
          const result = data as Loaded;
          setLoaded(result);
          invalidate(PATHS.balances, PATHS.movements);
          toast.success("Opening stock posted", result.adjustment_number);
        }}
      />
    </>
  );
}
