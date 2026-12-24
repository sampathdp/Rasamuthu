"use client";

import type { DocumentIssuer } from "@/components/erp/document";
import { COMPANY_NAME } from "@/lib/config";
import { api, fetchAll, type Query } from "./client";
import { useQuery } from "./query";
import type {
  AgingRow,
  Branch,
  Company,
  Customer,
  Lookup,
  Product,
  ProductCategory,
  SalesRepresentative,
  StockBalance,
  Supplier,
  UnitOfMeasure,
  Warehouse,
} from "./types";

/*
 * Reference lists used across screens. Each list is fetched in full (these tables stay
 * small) and cached under its API path, so invalidate("master-data/customers") after a
 * write refreshes every screen that shows customers.
 */

export const PATHS = {
  company: "master-data/company",
  branches: "master-data/branches",
  customers: "master-data/customers",
  products: "master-data/products",
  categories: "master-data/product-categories",
  units: "master-data/units-of-measure",
  suppliers: "master-data/suppliers",
  warehouses: "master-data/warehouses",
  reps: "master-data/sales-representatives",
  taxCategories: "master-data/tax-categories",
  paymentTerms: "master-data/payment-terms",
  customerCategories: "master-data/customer-categories",
  priceLists: "master-data/price-lists",
  salesRoutes: "master-data/sales-routes",
  routes: "distribution/routes",
  routeSchedules: "distribution/route-schedules",
  routeCustomers: "distribution/route-customers",
  mobileDevices: "mobile/devices",
  gpsLatest: "gps/latest",
  gpsHistory: "gps/history",
  balances: "inventory/balances",
  openingStock: "inventory/opening-stock",
  movements: "inventory/movements",
  loadingSheets: "inventory/loading-sheets",
  stockDashboard: "inventory/dashboard",
  grns: "purchasing/grns",
  purchaseInvoices: "purchasing/invoices",
  supplierPayments: "purchasing/payments",
  payables: "purchasing/payables",
  cheques: "accounting/cheques",
  deposits: "accounting/deposits",
  reconciliations: "accounting/reconciliations",
  expenses: "expenses",
  paymentOptions: "purchasing/payment-options",
  productionEntries: "production/entries",
  invoices: "sales/invoices",
  salesReturns: "sales/returns",
  reports: "reports",
} as const;

function key(path: string, query?: Query) {
  return query ? `${path}:${JSON.stringify(query)}` : `${path}:all`;
}

export function useList<T>(path: string, query?: Query, enabled = true) {
  return useQuery<T[]>(enabled ? key(path, query) : null, () => fetchAll<T>(path, query));
}

export const useBranches = () => useList<Branch>(PATHS.branches);

/** The company record, or null until it has been set up. */
export function useCompany() {
  return useQuery<Company | null>(`${PATHS.company}:one`, async () => (await api.get<{ data: Company | null }>(PATHS.company)).data);
}
export const useCustomers = () => useList<Customer>(PATHS.customers);
export const useProducts = () => useList<Product>(PATHS.products);
export const useCategories = () => useList<ProductCategory>(PATHS.categories);
export const useUnits = () => useList<UnitOfMeasure>(PATHS.units);
export const useSuppliers = () => useList<Supplier>(PATHS.suppliers);
export const useWarehouses = () => useList<Warehouse>(PATHS.warehouses);
export const useReps = () => useList<SalesRepresentative>(PATHS.reps);
export const useTaxCategories = () => useList<Lookup>(PATHS.taxCategories);
export const usePaymentTerms = () => useList<Lookup>(PATHS.paymentTerms);
export const useCustomerCategories = () => useList<Lookup>(PATHS.customerCategories);
export const usePriceLists = () => useList<Lookup>(PATHS.priceLists);
export const useSalesRoutes = () => useList<Lookup>(PATHS.salesRoutes);

/** Current stock and FIFO value per product and warehouse. */
export function useBalances(enabled = true) {
  return useQuery<StockBalance[]>(enabled ? `${PATHS.balances}:all` : null, () => fetchAll<StockBalance>(PATHS.balances, undefined, 200, 100));
}

/** Quantity on hand per product, optionally limited to one warehouse. */
export function stockIndex(balances: StockBalance[] | undefined, warehouseId?: string): Map<string, number> {
  const out = new Map<string, number>();
  for (const b of balances ?? []) {
    if (warehouseId && b.warehouse_id !== warehouseId) continue;
    out.set(b.product_id, (out.get(b.product_id) ?? 0) + Number.parseFloat(b.quantity));
  }
  return out;
}

/** Document header: company name plus the head-office branch address and phone. */
export function useIssuer(): DocumentIssuer {
  const { data } = useBranches();
  const { data: company } = useCompany();
  const name = company?.trading_name || company?.legal_name || COMPANY_NAME;
  const head = data?.find((b) => b.is_head_office) ?? data?.[0];
  const address = head
    ? [head.address_line1, head.address_line2, head.city].filter((part): part is string => typeof part === "string" && part.length > 0).join(", ")
    : "";
  const phone = typeof head?.phone === "string" && head.phone ? `Tel ${head.phone}` : "";
  return { name, lines: [head ? `${head.name} branch` : "", address, phone].filter(Boolean) };
}

/** Lookup by id for cross-referencing lists. */
export function byId<T extends { id: string }>(rows: T[] | undefined): Map<string, T> {
  return new Map((rows ?? []).map((r) => [r.id, r]));
}

/** Receivables ageing as of a date (needs reports.receivables.view). */
export function useAging(asOf: string, enabled = true) {
  return useQuery<{ as_of: string; rows: AgingRow[]; unallocated_receipts_by_customer_id?: Record<string, string> }>(enabled ? `${PATHS.reports}:aging:${asOf}` : null, async () => {
    const res = await api.get<{ data: { as_of: string; rows: AgingRow[]; unallocated_receipts_by_customer_id?: Record<string, string> } }>("reports/receivables-aging", { as_of: asOf });
    return res.data;
  });
}

/** Outstanding balance per customer id from an ageing report. */
export function outstandingIndex(rows: AgingRow[] | undefined): Map<string, number> {
  return new Map((rows ?? []).map((r) => [r.customer_id, Number.parseFloat(r.total_due)]));
}

export interface ProductPrice {
  id: string;
  price_list: { id: string; code: string | null; name: string | null } | null;
  product: { id: string; code: string | null; name: string | null } | null;
  unit: { id: string; code: string | null; name: string | null } | null;
  price: string;
  minimum_price: string;
  effective_from: string;
  effective_to: string | null;
  is_active: boolean;
}

/** Active selling prices on a date for one price list (default list when no id is given). */
export function useCurrentPrices(date: string | null, priceListId: string | undefined, enabled = true) {
  return useQuery<ProductPrice[]>(enabled && date && priceListId ? `pricing/prices:${priceListId}:${date}` : null, () =>
    fetchAll<ProductPrice>("pricing/prices", { price_list_id: priceListId, effective_on: date, is_active: 1 }),
  );
}

/** Active selling prices on a date across all price lists. */
export function useAllCurrentPrices(date: string | null, enabled = true) {
  return useQuery<ProductPrice[]>(enabled && date ? `pricing/prices:all:${date}` : null, () => fetchAll<ProductPrice>("pricing/prices", { effective_on: date, is_active: 1 }));
}

/** Selling price per product id (first active price found; base-unit prices win). */
export function priceIndex(prices: ProductPrice[] | undefined): Map<string, number> {
  const out = new Map<string, number>();
  for (const p of prices ?? []) {
    if (p.product && !out.has(p.product.id)) out.set(p.product.id, Number.parseFloat(p.price));
  }
  return out;
}
