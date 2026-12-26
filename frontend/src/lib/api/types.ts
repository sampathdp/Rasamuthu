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
  /** Shop position in decimal degrees; null until it is saved. */
  latitude: string | null;
  longitude: string | null;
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
  negative_stock_limit: string;
  standard_cost: string;
  status: MasterStatus;
  /** "Buy X get Y free", in base units. */
  free_issue?: {
    buy_quantity: string;
    free_quantity: string;
    free_product: Ref | null;
    valid_from: string;
    valid_to: string | null;
  } | null;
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

export interface ProductionPrice {
  price_list: Ref;
  price: string;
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
    prices: ProductionPrice[];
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
  invoice_discount_amount: string;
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
    unit?: { id: Ulid; code: string | null; name: string | null } | null;
    quantity: string;
    unit_price: string;
    price_source?: "batch" | "list" | "manual" | "printed" | "free" | null;
    discount_percent: string;
    gross_amount: string;
    discount_amount: string;
    net_amount: string;
    tax_amount: string;
    line_total: string;
    is_free_issue: boolean;
    /** Added by a free-issue rule; the server works it out again on save. */
    is_scheme_free_issue?: boolean;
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

/** The part of `GET customers/{id}/transactions` the customer form reads. */
export interface CustomerTransactions {
  /** `outstanding` is what is still open of the opening balance: the amount less what receipts have paid of it. */
  opening_balance: { amount: string; paid: string; outstanding: string; date: DateString; document_number: string; editable: boolean } | null;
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

/** What a receipt paid: invoices of the same day, older invoices, the opening balance, or nothing yet. */
export interface CollectionSplit {
  total: string;
  today: string;
  old: string;
  opening: string;
  advance: string;
}

interface DailyDocument {
  id: Ulid;
  customer_code: string;
  customer_name: string;
  representative: string | null;
}

/** Everything of one sales day (reports/daily-detail). A null part needs a permission the user lacks. */
export interface DailySalesDetail {
  date: DateString;
  sales: {
    invoice_count: number;
    customer_count: number;
    gross_sales: string;
    line_discounts: string;
    invoice_discounts: string;
    discounts: string;
    tax: string;
    total_sales: string;
    cash_sales: string;
    credit_sales: string;
    return_count: number;
    returns_total: string;
    sales_after_returns: string;
    balance_due: string;
    /** Left out by the server without "inventory.costs.view". */
    cost?: string;
    gross_margin?: string;
  };
  collections: (CollectionSplit & { receipt_count: number; pending_cheques: string; returned_cheques: string; by_method: (CollectionSplit & { name: string })[] }) | null;
  representatives: (Omit<CollectionSplit, "total"> & {
    name: string | null;
    invoice_count: number;
    discounts: string;
    cash_sales: string;
    credit_sales: string;
    total_sales: string;
    returns_total: string;
    collected: string;
  })[];
  invoices: (DailyDocument & { invoice_number: string; sale_type: string; gross: string; discount: string; tax: string; total: string; collected_today: string; balance_due: string })[] | null;
  receipts: (DailyDocument & CollectionSplit & { receipt_number: string; methods: string[]; against: { invoice_number: string; invoice_date: DateString; amount: string }[] })[] | null;
  returns: (DailyDocument & {
    return_number: string;
    invoice_number: string | null;
    invoice_date: DateString | null;
    reason: string | null;
    items: { name: string; unit: string; quantity: string; stock_condition: string }[];
    total: string;
  })[];
  items: { product_code: string; product_name: string; unit: string; sold_quantity: string; free_quantity: string; returned_quantity: string; discounts: string; gross_sales: string; returns_total: string }[];
  expenses: { expense_number: string; category: string; payee: string | null; description: string | null; representative: string | null; account: string | null; total: string }[] | null;
  reversed: (DailyDocument & { kind: "invoice" | "return" | "receipt"; number: string; reason: string | null; total: string })[];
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
  /** Left out by the server without "inventory.costs.view". */
  cost?: string;
  gross_margin?: string;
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
  tracking_status: "reporting" | "stale" | "no_data" | "day_off";
}

export interface GpsGap {
  from: Timestamp;
  to: Timestamp;
  minutes: number;
}

export interface GpsMatchedSegment {
  started_at: Timestamp;
  ended_at: Timestamp;
  status: "matched" | "unmatched";
  reason: string | null;
  confidence: number | null;
  point_count: number;
  /** Road-following polylines as [latitude, longitude]; empty when unmatched (use the raw points). */
  parts: [number, number][][];
}

export interface GpsMatchedRoute {
  provider: string | null;
  matched_segments: number;
  unmatched_segments: number;
  points_not_yet_processed: number;
  segments: GpsMatchedSegment[];
  /** False when the server has no road-matching provider: only straight lines between points exist. */
  configured: boolean;
  /** Estimated road routes between two consecutive points that no matched segment covers. */
  links: { started_at: Timestamp; ended_at: Timestamp; distance_meters: number | null; line: [number, number][] }[];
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
  matched_route: GpsMatchedRoute;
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

/* Supplier invoices, payments and payables (purchasing/*). */
export type PaymentStatus = "unpaid" | "partial" | "paid";

export interface PurchaseInvoice {
  id: Ulid;
  invoice_number: string;
  supplier_invoice_number: string;
  supplier: Ref | null;
  invoice_date: DateString;
  due_date: DateString;
  status: DocumentStatus;
  payment_status: PaymentStatus;
  grand_total: string;
  amount_paid: string;
  amount_credited: string;
  balance_due: string;
  notes: string | null;
  posted_at: Timestamp | null;
  reversal_reason: string | null;
  /** Present on a single invoice, not on list rows. */
  items?: {
    line_number: number;
    grn_number: string | null;
    grn_line_number: number | null;
    product: Ref;
    unit: Ref;
    quantity: string;
    unit_price: string;
    line_total: string;
  }[];
}

/** A posted GRN line that still waits for a supplier invoice. */
export interface UninvoicedLine {
  grn_id: Ulid;
  grn_number: string;
  received_date: DateString;
  line_number: number;
  product: Ref;
  unit: Ref;
  quantity: string;
  remaining_quantity: string;
  unit_cost: string;
}

export interface SupplierPayment {
  id: Ulid;
  payment_number: string;
  supplier: Ref | null;
  payment_date: DateString;
  payment_method: { code: string; name: string } | null;
  cash_bank_account: Ref | null;
  amount: string;
  allocated_amount: string;
  unallocated_amount: string;
  reference: string | null;
  status: DocumentStatus;
  notes: string | null;
  posted_at: Timestamp | null;
  reversal_reason: string | null;
  allocations?: { purchase_invoice_id: Ulid; invoice_number: string; supplier_invoice_number: string; amount: string }[];
}

export interface PaymentOptions {
  payment_methods: { id: string; code: string; name: string; method_type: string; requires_reference: boolean }[];
  cash_bank_accounts: { id: Ulid; code: string; name: string; account_kind: string }[];
}

export interface SupplierPayable {
  supplier: Ref;
  balance: string;
  open_invoices: number;
  open_total: string;
  overdue_total: string;
}

export interface SupplierStatement {
  supplier: Ref;
  date_from: DateString;
  date_to: DateString;
  opening_balance: string;
  total_debits: string;
  total_credits: string;
  closing_balance: string;
  entries: { date: DateString; document_type: string; document_number: string; description: string | null; debit: string; credit: string; balance: string }[];
}

/** `GET customers/{id}/statement`: positive balances are amounts the customer owes. */
export interface CustomerStatement extends Omit<SupplierStatement, "supplier" | "entries"> {
  customer: Ref;
  entries: (SupplierStatement["entries"][number] & { id: number })[];
}

/* Cheque register (accounting/cheques). */
export type ChequeStatus = "in_hand" | "deposited" | "cleared" | "returned" | "issued" | "cancelled";

export interface Cheque {
  id: Ulid;
  direction: "received" | "issued";
  cheque_number: string;
  bank: { id: number; code: string; name: string } | null;
  cheque_date: DateString;
  received_on: DateString | null;
  amount: string;
  drawer_name: string | null;
  customer: Ref | null;
  supplier: Ref | null;
  status: ChequeStatus;
  held_in: Ref | null;
  issued_from: Ref | null;
  deposited_to: Ref | null;
  deposited_on: DateString | null;
  deposit_number: string | null;
  slip_number: string | null;
  cleared_on: DateString | null;
  returned_on: DateString | null;
  return_reason: string | null;
  source: { type: "customer_receipt" | "supplier_payment"; id: Ulid; number: string } | null;
}

/* Bank deposits (accounting/deposits). */
export interface BankDeposit {
  id: Ulid;
  deposit_number: string;
  deposit_type: "cash" | "cheque";
  deposit_date: DateString;
  amount: string;
  slip_number: string | null;
  notes: string | null;
  status: "posted" | "reversed";
  from_account: Ref | null;
  bank_account: Ref | null;
  cheque_count: number;
  slips: { id: Ulid; name: string; mime_type: string; size_bytes: number }[];
  reversed_at: string | null;
  reversal_reason: string | null;
}

export interface DepositOptions {
  cash_accounts: { id: Ulid; code: string; name: string; branch_id: number; balance: string }[];
  bank_accounts: { id: Ulid; code: string; name: string; branch_id: number }[];
}

/* Bank reconciliation (accounting/reconciliations). */
export interface ReconciliationLine {
  id: number;
  entry_date: DateString;
  entry_number: string;
  source: string;
  reference: string | null;
  description: string | null;
  debit: string;
  credit: string;
  ticked: boolean;
  /** The reversal (or reversed entry) of this line; the two are ticked together. */
  pair_line_id: number | null;
  statement_line_id: number | null;
}

export interface BankReconciliation {
  id: Ulid;
  bank_account: Ref | null;
  statement_date: DateString;
  statement_opening_balance: string;
  statement_closing_balance: string;
  book_balance: string;
  difference: string;
  status: "draft" | "completed";
  notes: string | null;
  ticked_count: number;
  completed_at: string | null;
  /** Present on the detail response only. */
  lines?: ReconciliationLine[];
  statement_lines?: BankStatementLine[];
  unmatched_statement_count?: number;
  import?: { imported: number; matched: number };
}

export interface ReconciliationOptions {
  bank_accounts: { id: Ulid; code: string; name: string; last_statement_date: DateString | null; last_statement_balance: string | null; draft_id: Ulid | null }[];
  counter_accounts: { id: Ulid; code: string; name: string }[];
}

export interface BankStatementLine {
  id: number;
  date: DateString;
  description: string | null;
  reference: string | null;
  /** Money in is positive, money out is negative. */
  amount: string;
  matched_line_id: number | null;
  match_method: "auto" | "manual" | null;
}

export interface BankTransaction {
  id: Ulid;
  transaction_number: string;
  transaction_type: "charge" | "interest";
  transaction_date: DateString;
  amount: string;
  status: "posted" | "reversed";
  reference: string | null;
  description: string | null;
  bank_account: Ref | null;
}

/* Cash book, bank book and daily cash summary (accounting/reports). */
export interface CashBankBook {
  book: "cash" | "bank";
  cash_bank_account: { id: Ulid; code: string; name: string; account_kind: string };
  date_from: DateString;
  date_to: DateString;
  opening_balance: string;
  lines: { entry_date: DateString; entry_number: string; source: string; reference: string | null; description: string | null; receipt: string; payment: string; running_balance: string }[];
  total_receipts: string;
  total_payments: string;
  closing_balance: string;
  pagination: { page: number; per_page: number; total: number };
}

export interface DailyCashSummary {
  date: DateString;
  accounts: {
    cash_bank_account: { id: Ulid; code: string; name: string; account_kind: string };
    opening_balance: string;
    receipts: string;
    payments: string;
    closing_balance: string;
    by_source: { source: string; receipts: string; payments: string; lines: number }[];
  }[];
  totals: { opening_balance: string; receipts: string; payments: string; closing_balance: string };
}

/* Expenses (expenses). */
export interface Expense {
  id: Ulid;
  expense_number: string;
  expense_date: DateString;
  status: "submitted" | "approved" | "rejected" | "posted" | "reversed" | "draft" | "cancelled";
  origin: string;
  payee_name: string | null;
  net_amount: string;
  tax_amount: string;
  total_amount: string;
  description: string | null;
  reference: string | null;
  rejection_reason: string | null;
  reversal_reason: string | null;
  category: { id: number; code: string; name: string } | null;
  branch: Ref | null;
  paid_from_account: Ref | null;
  supplier: Ref | null;
  created_by_me: boolean;
  approved_at: string | null;
  posted_at: string | null;
}

export interface ExpenseOptions {
  branches: { id: Ulid; code: string; name: string }[];
  categories: { id: number; code: string; name: string; requires_approval: boolean }[];
  paid_from_accounts: { id: Ulid; code: string; name: string; account_kind: string; branch_id: number }[];
  suppliers: { id: Ulid; code: string; name: string }[];
  payment_methods: { id: number; code: string; name: string }[];
  locked_branch_id: number | null;
}

/* Financial years (accounting/financial-years). */
export interface AccountingPeriod {
  id: number;
  period_number: number;
  name: string;
  start_date: DateString;
  end_date: DateString;
  status: "open" | "closed";
}

export interface FinancialYear {
  id: number;
  code: string;
  start_date: DateString;
  end_date: DateString;
  status: "open" | "closed";
  periods: AccountingPeriod[];
}

export interface YearClosingPreview {
  profit: string;
  branches: { branch_id: number; profit: string; accounts: number }[];
  blockers: string[];
}

export interface OpeningBalanceResult {
  journal_entry: string | null;
  total_debit: string;
  total_credit: string;
  /** Positive: credited to Opening Balance Equity. Negative: debited. */
  balancing_to_equity: string;
  lines: number;
}
