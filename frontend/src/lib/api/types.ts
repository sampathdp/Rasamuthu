/*
 * Shapes returned by the Rasamuthu ERP Laravel API (/api/v1). Money and quantities are
 * strings with a fixed scale; convert with toNumber() only for display and arithmetic hints.
 * Identifiers are public ULIDs.
 */

export type Ulid = string;
export type DateString = string; // YYYY-MM-DD (Asia/Colombo business date)
export type Timestamp = string; // ISO-8601 UTC

export interface Ref {
  id: Ulid;
  code: string | null;
  name: string | null;
}

export interface Paginated<T> {
  data: T[];
  meta: { current_page: number; per_page: number; total: number; last_page: number };
}

export interface User {
  id: Ulid;
  name: string;
  username: string;
  email: string | null;
  phone: string | null;
  status: string;
  must_change_password: boolean;
  last_login_at: Timestamp | null;
  /** Role codes, e.g. "super_administrator". */
  roles?: string[];
  default_branch?: { id: Ulid; code: string; name: string } | null;
  branch_locked?: boolean;
  created_at?: Timestamp | null;
}

export interface Lookup {
  id: Ulid;
  code: string;
  name: string;
  is_active: boolean;
  [extra: string]: unknown;
}

export interface Branch {
  id: Ulid;
  code: string;
  name: string;
  is_active: boolean;
  is_head_office?: boolean;
  [extra: string]: unknown;
}

/** The single legal company (ADR-0003). */
export interface Company {
  id: Ulid;
  code: string;
  legal_name: string;
  trading_name: string | null;
  business_registration_number: string | null;
  taxpayer_identification_number: string | null;
  address_line1: string | null;
  address_line2: string | null;
  city: string | null;
  district: string | null;
  province: string | null;
  postal_code: string | null;
  country_code: string;
  phone: string | null;
  email: string | null;
  website: string | null;
  base_currency_code: string;
  timezone: string;
  financial_year_start_month: number;
  is_active: boolean;
}

export type MasterStatus = "active" | "inactive";

export interface Contact {
  name: string;
  designation: string | null;
  phone: string | null;
  mobile: string | null;
  email: string | null;
  is_primary: boolean;
}

export interface Address {
  address_type: "billing" | "delivery";
  line1: string;
  line2: string | null;
  city: string | null;
  district: string | null;
  province: string | null;
  postal_code: string | null;
  is_default: boolean;
}

export interface Customer {
  id: Ulid;
  code: string;
  name: string;
  business_name: string | null;
  status: MasterStatus;
  branch?: Ref | null;
  category?: Ref | null;
  sales_route?: Ref | null;
  sales_representative?: Ref | null;
  price_list?: Ref | null;
  tax_category?: Ref | null;
  business_registration_number: string | null;
  vat_registration_number: string | null;
  nic_number: string | null;
  phone: string | null;
  email: string | null;
  credit: {
    is_credit_allowed: boolean;
    credit_limit: string;
    credit_days: number;
    payment_term?: Ref | null;
  };
  notes: string | null;
  contacts?: Contact[];
  addresses?: Address[];
  created_at: Timestamp | null;
  updated_at: Timestamp | null;
}

export type ProductType =
  | "raw_material"
  | "packaging_material"
  | "semi_finished"
  | "finished_good"
  | "trading_good"
  | "consumable"
  | "service";

export interface Product {
  id: Ulid;
  code: string;
  barcode: string | null;
  name: string;
  short_name: string | null;
  description: string | null;
  product_type: ProductType;
  branch?: Ref | null;
  category?: Ref | null;
  base_unit?: Ref | null;
  sales_unit?: Ref | null;
  purchase_unit?: Ref | null;
  tax_category?: Ref | null;
  is_stock_tracked: boolean;
  is_batch_tracked: boolean;
  is_sellable: boolean;
  is_purchasable: boolean;
  is_manufactured: boolean;
  reorder_level: string;
  reorder_quantity: string;
  standard_cost: string;
  status: MasterStatus;
  created_at: Timestamp | null;
  updated_at: Timestamp | null;
}

export interface ProductCategory {
  id: Ulid;
  code: string;
  name: string;
  description: string | null;
  parent?: Ref | null;
  is_active: boolean;
}

export interface UnitOfMeasure {
  id: Ulid;
  code: string;
  name: string;
  description?: string | null;
  uom_category?: string;
  ratio_to_category_base?: string;
  is_category_base?: boolean;
  decimal_places: number;
  is_active: boolean;
}

export interface Supplier {
  id: Ulid;
  code: string;
  name: string;
  business_name: string | null;
  status: MasterStatus;
  payment_term?: Ref | null;
  tax_category?: Ref | null;
  business_registration_number: string | null;
  vat_registration_number: string | null;
  credit_days: number;
  phone: string | null;
  email: string | null;
  notes: string | null;
  contacts?: Contact[];
  addresses?: Address[];
}

export interface Warehouse {
  id: Ulid;
  code: string;
  name: string;
  warehouse_type: string;
  branch?: Ref | null;
  sales_representative?: { id: Ulid; code: string; name: string } | null;
  allow_negative_stock: boolean;
  is_sellable_stock: boolean;
  address: string | null;
  is_active: boolean;
}

export interface SalesRepresentative {
  id: Ulid;
  code: string;
  name: string;
  status: MasterStatus;
  branch?: Ref | null;
  user?: { id: Ulid; username: string; name: string } | null;
  nic_number: string | null;
  phone: string | null;
  joined_on: DateString | null;
  cash_holding_limit: string | null;
}

export interface StockBalance {
  product_id: Ulid;
  product_code: string;
  product_name: string;
  warehouse_id: Ulid;
  warehouse_code: string;
  warehouse_name: string;
  unit: string;
  quantity: string;
  average_unit_cost: string;
  total_value: string;
  updated_at: string;
}

export interface StockMovement {
  id: Ulid;
  movement_date: DateString;
  movement_type: string;
  product_id: Ulid;
  product_code: string;
  product_name: string;
  warehouse_id: Ulid;
  warehouse_code: string;
  quantity: string;
  unit_cost: string;
  total_cost: string;
  bucket_quantity_after: string;
  valuation_quantity_after: string;
  source_type: string;
  source_reference: string | null;
  counterpart_warehouse_id?: Ulid | null;
  counterpart_warehouse_code?: string | null;
  counterpart_warehouse_name?: string | null;
  created_at: string;
}

export type DocumentStatus = "draft" | "posted" | "cancelled" | "reversed";

export interface GoodsReceivedNote {
  id: Ulid;
  grn_number: string;
  received_date: DateString;
  status: DocumentStatus;
  supplier?: Ref | null;
  warehouse?: Ref | null;
  supplier_delivery_reference: string | null;
  total_cost: string;
  notes: string | null;
  posted_at: Timestamp | null;
  created_at: Timestamp | null;
  /** Present on list responses. */
  line_count?: number;
  items?: {
    line_number: number;
    product: Ref;
    unit: Ref;
    quantity: string;
    base_quantity: string;
    unit_cost: string;
    total_cost: string;
  }[];
}

export interface ProductionEntry {
  id: Ulid;
  entry_number: string;
  production_date: DateString;
  status: DocumentStatus;
  warehouse?: Ref | null;
  batch_reference: string | null;
  total_cost: string;
  notes: string | null;
  posted_at: Timestamp | null;
  created_at: Timestamp | null;
  /** Present on list responses. */
  line_count?: number;
  items?: {
    line_number: number;
    product: Ref;
    unit: Ref;
    quantity: string;
    base_quantity: string;
    unit_cost: string;
    total_cost: string;
  }[];
}

/** The branch a document belongs to, with the identity printed on it. */
export interface InvoiceBranch {
  id: Ulid;
  code: string;
  name: string;
  legal_name: string | null;
  taxpayer_identification_number: string | null;
  vat_registration_number: string | null;
  address_line1: string | null;
  address_line2: string | null;
  city: string | null;
  phone: string | null;
}

export interface SalesInvoice {
  id: Ulid;
  branch?: InvoiceBranch;
  invoice_number: string;
  sale_type: "cash" | "credit";
  status: DocumentStatus;
  payment_status: "unpaid" | "partial" | "paid";
  origin: string;
  invoice_date: DateString;
  due_date: DateString;
  customer?: { id: Ulid; code: string; name: string };
  sales_representative?: { id: Ulid; code: string; name: string } | null;
  warehouse?: { id: Ulid; code: string; name: string };
  notes: string | null;
  prices_include_tax: boolean;
  gross_total: string;
  discount_total: string;
  net_total: string;
  tax_total: string;
  grand_total: string;
  amount_paid: string;
  amount_credited: string;
  balance_due: string;
  posted_at: Timestamp | null;
  items?: {
    line_number: number;
    product_id: Ulid | null;
    product_code: string | null;
    product_name: string | null;
    quantity: string;
    unit_price: string;
    gross_amount: string;
    discount_amount: string;
    net_amount: string;
    tax_amount: string;
    line_total: string;
    is_free_issue: boolean;
  }[];
}

export interface SalesReturn {
  id: Ulid;
  return_number: string;
  status: DocumentStatus;
  origin: string;
  return_date: DateString;
  reason: string | null;
  net_total: string;
  tax_total: string;
  grand_total: string;
  invoice?: { id: Ulid; invoice_number: string } | null;
  customer?: { id: Ulid; code: string; name: string };
  sales_representative?: { id: Ulid; code: string; name: string } | null;
  posted_at: Timestamp | null;
}

export interface CreditCheck {
  customer: Ref;
  is_credit_allowed: boolean;
  credit_limit: string;
  credit_days: number;
  outstanding_balance: string;
  proposed_amount: string;
  exposure: string;
  available_credit: string;
  decision: string;
  can_override: boolean;
  warnings: { code: string; message: string }[];
}

export interface PriceLookup {
  found: boolean;
  date: DateString;
  product: Ref;
  unit: Ref;
  price_list: Ref | null;
  price: {
    id: Ulid;
    price: string;
    minimum_price: string;
    currency_code: string;
    prices_include_tax: boolean;
  } | null;
  explanation: string;
}

export interface SalesSummaryRow {
  group_key: string | null;
  group_label: string | null;
  invoice_count: number;
  cash_sales: string;
  credit_sales: string;
  net_sales: string;
  tax: string;
  gross_sales: string;
  cost: string;
  gross_margin: string;
  outstanding: string;
  /** Value of posted returns, already deducted from the amounts above. */
  returns_total: string;
}

export interface AgingRow {
  customer_id: Ulid;
  code: string;
  name: string;
  credit_limit: string;
  total_due: string;
  not_due: string;
  days_1_30: string;
  days_31_60: string;
  days_61_90: string;
  days_over_90: string;
  /** Balance brought forward from the previous system (no invoice); already included in total_due. */
  opening_balance: string;
}

/* ---------- Distribution: route management (no customer coordinates) ---------- */

export interface RouteSchedule {
  id: Ulid;
  sales_route?: Ref | null;
  /** ISO weekday: 1 = Monday … 7 = Sunday. */
  day_of_week: number;
  day_name: string;
  sales_representative?: Ref | null;
  effective_from: DateString;
  effective_to: DateString | null;
  notes: string | null;
  ended_at: Timestamp | null;
}

export interface SalesRoute {
  id: Ulid;
  code: string;
  name: string;
  area: string | null;
  description: string | null;
  status: "active" | "inactive";
  branch?: Ref | null;
  customer_count?: number;
  schedules?: RouteSchedule[];
  created_at: Timestamp | null;
  updated_at: Timestamp | null;
}

export interface RouteCustomerSummary {
  id: Ulid;
  code: string;
  name: string;
  phone: string | null;
  address: string | null;
  city: string | null;
  status: string;
}

export interface RouteCustomer {
  visit_sequence: number;
  customer: RouteCustomerSummary;
  sales_route?: Ref | null;
  previous_sales_route?: Ref | null;
  assigned_from: Timestamp;
  assigned_to: Timestamp | null;
  assigned_by?: string | null;
  ended_by?: string | null;
  end_reason: string | null;
}

export interface RouteCustomerSearchRow extends RouteCustomerSummary {
  sales_route: Ref | null;
}

/* ---------- GPS monitoring (uploaded device points; not real-time) ---------- */

export interface GpsPoint {
  latitude: string;
  longitude: string;
  accuracy_meters: string | null;
  speed_mps: string | null;
  heading_degrees: number | null;
  event_type: string;
  recorded_at: Timestamp;
  received_at: Timestamp;
}

export interface GpsLatestRow {
  sales_representative: Ref;
  todays_route: Ref | null;
  latest_point: GpsPoint | null;
  last_received_at: Timestamp | null;
  minutes_since_last_point: number | null;
  tracking_status: "reporting" | "stale" | "no_data";
}

export interface GpsGap {
  from: Timestamp;
  to: Timestamp;
  minutes: number;
}

export interface GpsHistory {
  date: DateString;
  timezone: string;
  sales_representative: Ref;
  summary: {
    point_count: number;
    first_recorded_at: Timestamp | null;
    last_recorded_at: Timestamp | null;
    distance_km: number;
    average_accuracy_meters: number | null;
    gap_threshold_minutes: number;
    gaps: GpsGap[];
    truncated: boolean;
  };
  points: GpsPoint[];
  planned: {
    sales_route: Ref & { area: string | null };
    customers: (RouteCustomerSummary & { visit_sequence: number })[];
  }[];
}

export type MobileDeviceStatus = "pending" | "active" | "blocked" | "retired";

export interface MobileDevice {
  id: Ulid;
  device_identifier: string;
  platform: string;
  model: string | null;
  os_version: string | null;
  app_version: string | null;
  status: MobileDeviceStatus;
  registered_by: { id: Ulid; username: string; name: string } | null;
  approved_by: { id: Ulid; username: string; name: string } | null;
  approved_at: Timestamp | null;
  last_seen_at: Timestamp | null;
  last_synced_at: Timestamp | null;
  registered_at: Timestamp | null;
  sales_representative: { id: Ulid; code: string; name: string } | null;
}

export type LoadingSheetType = "load" | "return" | "damage";
export type LoadingSheetConfirmation = "pending" | "confirmed" | null;

export interface LoadingSheetWarehouse {
  id: Ulid;
  code: string;
  name: string;
  type: string;
}

export interface LoadingSheetItem {
  line_number: number;
  product: { id: Ulid; code: string; name: string };
  unit: string | null;
  quantity: string;
  base_quantity: string;
  unit_cost?: string;
  total_cost?: string;
}

/** A representative load, return or damage hand-over (a stock transfer with its paperwork). */
export interface LoadingSheet {
  id: Ulid;
  sheet_number: string;
  transfer_number: string;
  type: LoadingSheetType | null;
  transfer_date: DateString;
  created_at: string | null;
  status: DocumentStatus;
  confirmation_status: LoadingSheetConfirmation;
  notes: string | null;
  reason: string | null;
  source_warehouse?: LoadingSheetWarehouse;
  destination_warehouse?: LoadingSheetWarehouse;
  sales_representative?: { id: Ulid; code: string; name: string } | null;
  issued_by?: { id: Ulid; name: string } | null;
  issued_at: string | null;
  received_by?: { id: Ulid; name: string } | null;
  confirmed_at: string | null;
  items?: LoadingSheetItem[];
}

export interface StockDashboardRepresentative {
  warehouse: { id: Ulid; code: string; name: string };
  sales_representative: { id: Ulid; code: string; name: string } | null;
  product_lines: number;
  remaining_quantity: string;
  loaded_quantity: string;
  returned_quantity: string;
  damaged_quantity: string;
  sold_quantity: string;
  invoice_count: number;
  sales_total: string;
  stock_value?: string;
}

export interface StockDashboard {
  date_from: DateString;
  date_to: DateString;
  main: {
    warehouses: { id: Ulid; code: string; name: string; type: string; product_lines: number; total_quantity: string; stock_value?: string }[];
    total_quantity: string;
    product_lines: number;
    stock_value?: string;
  };
  representatives: StockDashboardRepresentative[];
  damaged_stock: { total_quantity: string; product_lines: number };
  transfers: { sheet_count: number; by_type: Record<LoadingSheetType, number> };
}
