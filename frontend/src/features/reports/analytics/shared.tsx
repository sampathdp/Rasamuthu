"use client";

/* Types and helpers of the Reports & Analytics screens. */

import { api, data } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { amount, date, int, label, num, qty } from "@/lib/format";

export interface ReportDefinition {
  key: string;
  group: string;
  title: string;
  description: string;
  date_basis: string;
  filters: string[];
  groupings: Record<string, string>;
  searchable: boolean;
}

export interface ReportCatalogue {
  reports: ReportDefinition[];
  unavailable: { group: string; title: string; dependency: string }[];
}

export type ValueType = "text" | "date" | "int" | "money" | "qty" | "percent";

export interface ReportColumnDef {
  key: string;
  label: string;
  type: ValueType;
  sortable: boolean;
  link: string | null;
}

export type ReportRow = Record<string, string | number | null>;

export interface ReportCardDef {
  label: string;
  value: string | number | null;
  type: ValueType;
  note?: string;
  report?: string;
}

export interface ReportResult {
  data: {
    report: ReportDefinition;
    columns: ReportColumnDef[];
    rows: ReportRow[];
    totals: Record<string, string | number>;
    summary: ReportCardDef[];
    filters: { name: string; label: string; value: string }[];
    generated_at: string;
  };
  meta: { current_page: number; per_page: number; total: number; last_page: number };
}

export interface FilterOptions {
  references: Record<string, { value: string; label: string }[]>;
  choices: Record<string, { label: string; options: Record<string, string> }>;
  financial_years: { code: string; start_date: string; end_date: string }[];
}

export const GROUPS: Record<string, string> = {
  sales: "Sales",
  collections: "Collections",
  receivables: "Receivables",
  inventory: "Inventory",
  financial: "Financial",
  performance: "Representative Performance",
};

export const useCatalogue = () => useQuery<ReportCatalogue>("reports:catalogue", () => data(api.get<{ data: ReportCatalogue }>("reports/catalog")));

export const useFilterOptions = () => useQuery<FilterOptions>("reports:filter-options", () => data(api.get<{ data: FilterOptions }>("reports/filter-options")));

export const reportHref = (report: ReportDefinition) => `/reports/${report.group}/${report.key}`;

/** Values that are stored codes, such as "in_hand", and read better as words. */
const CODE_KEYS = new Set(["status", "movement_type", "direction"]);

export function formatValue(type: ValueType, value: string | number | null | undefined, key = ""): string {
  if (value === null || value === undefined || value === "") return "—";
  switch (type) {
    case "money":
      return amount(num(value));
    case "int":
      return int(num(value));
    case "qty":
      return qty(num(value));
    case "percent":
      return `${num(value).toFixed(2)}%`;
    case "date":
      return date(String(value));
    default:
      return CODE_KEYS.has(key) ? label(String(value)) : String(value);
  }
}

export const isNumeric = (type: ValueType) => type === "money" || type === "int" || type === "qty" || type === "percent";
