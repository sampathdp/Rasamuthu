import {
  ListChecks,
  ArrowLeftRight,
  Banknote,
  BookOpen,
  Smartphone,
  CalendarDays,
  MapPin,
  MapPinned,
  Route,
  RotateCcw,
  ScrollText,
  ShieldCheck,
  UserPlus,
  Boxes,
  Building2,
  Factory,
  ChartColumn,
  ClipboardCheck,
  ClipboardList,
  FileText,
  HandCoins,
  History,
  Landmark,
  LayoutDashboard,
  Package,
  PackagePlus,
  Receipt,
  Ruler,
  Settings,
  Tags,
  Truck,
  UserCheck,
  UserCog,
  Users,
  Wallet,
  Warehouse,
  type LucideIcon,
} from "lucide-react";

export interface NavItem {
  href: string;
  label: string;
  icon: LucideIcon;
  /** Backend permission needed to open the screen; the item is hidden without it. */
  permission?: string;
  /** Any one of these permissions is enough. */
  anyOf?: string[];
  /** Report group (e.g. "collections"): the sidebar lists that group's reports as sub-items. */
  reportGroup?: string;
  /** Highlighted only on this exact address, not on the pages under it. */
  exact?: boolean;
}
export interface NavSection {
  title: string;
  items: NavItem[];
}

export const NAV: NavSection[] = [
  { title: "Overview", items: [{ href: "/", label: "Dashboard", icon: LayoutDashboard }] },
  {
    title: "Master Data",
    items: [
      { href: "/customers", label: "Customers", icon: Users, permission: "master_data.customers.view", exact: true },
      { href: "/customers/map", label: "Customer Map", icon: MapPin, permission: "master_data.customers.view" },
      { href: "/products", label: "Products", icon: Package, permission: "master_data.products.view" },
      { href: "/categories", label: "Categories", icon: Tags, permission: "master_data.products.view" },
      { href: "/units", label: "Units of Measure", icon: Ruler, permission: "master_data.products.view" },
      { href: "/suppliers", label: "Suppliers", icon: Truck, permission: "master_data.suppliers.view" },
      { href: "/warehouses", label: "Warehouses", icon: Warehouse, permission: "master_data.warehouses.view" },
      { href: "/sales-reps", label: "Sales Representatives", icon: UserCheck, permission: "master_data.representatives.view" },
    ],
  },
  {
    title: "Inventory",
    items: [
      { href: "/inventory/stock", label: "Stock Overview", icon: Boxes, permission: "inventory.view" },
      { href: "/inventory/by-warehouse", label: "Stock by Warehouse", icon: Building2, permission: "inventory.view" },
      { href: "/inventory/movements", label: "Stock Movements", icon: ArrowLeftRight, permission: "inventory.view" },
      { href: "/inventory/loading-sheets", label: "Loading Sheets", icon: ClipboardCheck, permission: "inventory.view" },
      { href: "/inventory/rep-stock", label: "Rep Stock", icon: Truck, permission: "inventory.view_all" },
      { href: "/inventory/opening-stock", label: "Opening Stock", icon: PackagePlus, permission: "inventory.adjust.post" },
    ],
  },
  {
    title: "Production",
    items: [{ href: "/production", label: "Production Entries", icon: Factory, permission: "production.view" }],
  },
  {
    title: "Purchasing",
    items: [
      { href: "/purchasing/grn", label: "Goods Received Notes", icon: ClipboardList, permission: "purchasing.view" },
      { href: "/purchasing/history", label: "Purchase History", icon: History, permission: "purchasing.view" },
      { href: "/purchasing/invoices", label: "Supplier Invoices", icon: FileText, permission: "purchasing.view" },
      { href: "/purchasing/payments", label: "Supplier Payments", icon: HandCoins, permission: "purchasing.view" },
      { href: "/purchasing/payables", label: "Supplier Payables", icon: Wallet, permission: "purchasing.view" },
    ],
  },
  {
    title: "Sales",
    items: [
      { href: "/sales/invoices", label: "Sales Invoices", icon: Receipt, permission: "sales.invoices.view" },
      { href: "/sales/history", label: "Invoice History", icon: FileText, permission: "sales.invoices.view" },
      { href: "/sales/returns", label: "Sales Returns", icon: RotateCcw, permission: "sales.returns.create" },
    ],
  },
  {
    title: "Sales & Distribution",
    items: [
      { href: "/distribution/routes", label: "Route Management", icon: Route, permission: "distribution.routes.view" },
      { href: "/distribution/route-customers", label: "Customer Route Assignment", icon: UserPlus, permission: "distribution.routes.view" },
      { href: "/distribution/schedules", label: "Rep Route Assignment", icon: CalendarDays, permission: "distribution.routes.view" },
      { href: "/gps", label: "GPS Tracking & History", icon: MapPinned, permission: "gps.view" },
      { href: "/mobile-devices", label: "Mobile Devices", icon: Smartphone, permission: "mobile.devices.manage" },
    ],
  },
  {
    title: "Finance",
    items: [
      { href: "/finance/receipts", label: "Customer Receipts", icon: Banknote, permission: "collections.receipts.view" },
      { href: "/finance/expenses", label: "Expenses", icon: Receipt, permission: "expenses.view" },
      { href: "/finance/cheques", label: "Cheque Register", icon: Landmark, permission: "accounting.cheques.view" },
      { href: "/finance/deposits", label: "Bank Deposits", icon: Landmark, permission: "accounting.deposits.view" },
      { href: "/accounting/financial-years", label: "Financial Years", icon: CalendarDays, permission: "accounting.reports.view" },
      { href: "/accounting/opening-balances", label: "Opening Balances", icon: ScrollText, permission: "accounting.journals.post" },
      { href: "/finance/cash-book", label: "Cash Book", icon: BookOpen, permission: "accounting.reports.view" },
      { href: "/finance/bank-book", label: "Bank Book", icon: BookOpen, permission: "accounting.reports.view" },
      { href: "/finance/daily-cash", label: "Daily Cash Summary", icon: Wallet, permission: "accounting.reports.view" },
      { href: "/finance/reconciliation", label: "Bank Reconciliation", icon: ListChecks, permission: "accounting.reconciliation.view" },
      { href: "/finance/cash-bank-accounts", label: "Cash & Bank Accounts", icon: Landmark, permission: "accounting.accounts.view" },
      { href: "/finance/outstanding", label: "Customer Outstanding", icon: Wallet, permission: "reports.receivables.view" },
      { href: "/finance/overview", label: "Financial Overview", icon: ChartColumn, permission: "reports.sales.view" },
    ],
  },
  {
    title: "Reports & Analytics",
    items: [
      { href: "/reports", label: "Reports Dashboard", icon: LayoutDashboard, exact: true, anyOf: ["reports.sales.view", "reports.receivables.view", "reports.inventory.view", "collections.receipts.view", "accounting.reports.view"] },
      { href: "/reports/daily", label: "Daily Sales Report", icon: CalendarDays, permission: "reports.sales.view" },
      { href: "/reports/sales", label: "Sales Reports", icon: ChartColumn, permission: "reports.sales.view", reportGroup: "sales" },
      { href: "/reports/collections", label: "Collection Reports", icon: Banknote, permission: "collections.receipts.view", reportGroup: "collections" },
      { href: "/reports/receivables", label: "Receivable Reports", icon: Wallet, permission: "reports.receivables.view", reportGroup: "receivables" },
      { href: "/reports/inventory", label: "Inventory Reports", icon: Boxes, permission: "reports.inventory.view", reportGroup: "inventory" },
      { href: "/reports/financial", label: "Financial Reports", icon: ScrollText, anyOf: ["accounting.reports.view", "tax.view", "expenses.view"], reportGroup: "financial" },
      { href: "/reports/performance", label: "Rep Performance", icon: UserCheck, anyOf: ["reports.sales.view", "gps.view"], reportGroup: "performance" },
    ],
  },
  {
    title: "Settings",
    items: [
      { href: "/settings/business", label: "Business & Branches", icon: Settings, permission: "master_data.lookups.view" },
      { href: "/settings/users", label: "Users", icon: Users, permission: "users.view" },
      { href: "/settings/roles", label: "Roles & Permissions", icon: ShieldCheck, permission: "roles.view" },
      { href: "/settings/audit-log", label: "Audit Log", icon: ScrollText, permission: "audit.view" },
      { href: "/settings/profile", label: "User Profile", icon: UserCog },
    ],
  },
];

export function isActive(pathname: string, href: string, exact = false): boolean {
  if (href === "/" || exact) return pathname === href;
  return pathname === href || pathname.startsWith(href + "/");
}
