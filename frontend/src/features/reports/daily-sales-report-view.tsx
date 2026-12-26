"use client";

/*
 * Everything of one sales day on one page: sales, discounts, collections of today's and of old
 * invoices, returns, items and expenses. Each table is described once as plain values, and the
 * screen, the printed page and the Excel sheets are all made from that description.
 */

import { Banknote, FileSpreadsheet, History, Percent, Printer, Receipt, ShoppingCart, Undo2, Wallet } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { KpiCard, KpiGrid, ReportToolbar, reportTable } from "@/components/erp/report-kit";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { DateInput, Select } from "@/components/ui/form";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { PageSkeleton } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useIssuer } from "@/lib/api/resources";
import type { DailySalesDetail } from "@/lib/api/types";
import { amount, date, label, num, qty } from "@/lib/format";
import { downloadWorkbook, type XlsxValue } from "@/lib/spreadsheet";
import { useToday } from "@/lib/use-today";
import { useFilterOptions } from "./analytics/shared";

interface ReportSection {
  /** Also the name of the Excel sheet. */
  title: string;
  note?: string;
  empty: string;
  header: string[];
  rows: { key: string; href?: string; cells: XlsxValue[] }[];
  /** Columns added up in the last row. */
  totals?: number[];
}

const money = (value: string | undefined): XlsxValue => ({ money: num(value ?? "0") });
const text = (value: XlsxValue) => (typeof value === "string" ? value : typeof value === "number" ? qty(value) : amount(value.money));
const plain = (value: XlsxValue) => (typeof value === "string" ? 0 : typeof value === "number" ? value : value.money);

function totalRow({ rows, header, totals }: ReportSection): XlsxValue[] | null {
  if (!totals || rows.length === 0) return null;
  return header.map((_, column) => {
    if (column === 0) return "Total";
    if (!totals.includes(column)) return "";
    const sum = rows.reduce((total, row) => total + plain(row.cells[column]), 0);
    return typeof rows[0].cells[column] === "number" ? sum : { money: Math.round(sum * 100) / 100 };
  });
}

/** Label and value lines. A line without a value is left out. */
function lines(title: string, note: string, values: [string, XlsxValue | null][]): ReportSection {
  return {
    title,
    note,
    empty: "",
    header: ["Description", "Value"],
    rows: values.filter((line): line is [string, XlsxValue] => line[1] !== null).map(([name, value]) => ({ key: name, cells: [name, value] })),
  };
}

function summarySections({ sales, collections }: DailySalesDetail): ReportSection[] {
  const sections = [
    lines("Sales summary", "Posted invoices and returns of the day.", [
      ["Invoices", sales.invoice_count],
      ["Customers", sales.customer_count],
      ["Gross sales", money(sales.gross_sales)],
      ["Item discounts", money(sales.line_discounts)],
      ["Invoice discounts", money(sales.invoice_discounts)],
      ["Total discounts", money(sales.discounts)],
      ["Tax", money(sales.tax)],
      ["Total sales", money(sales.total_sales)],
      ["Cash sales", money(sales.cash_sales)],
      ["Credit sales", money(sales.credit_sales)],
      ["Returns", money(sales.returns_total)],
      ["Sales after returns", money(sales.sales_after_returns)],
      ["Today's invoices still unpaid (now)", money(sales.balance_due)],
      ["Cost of goods, after returns", sales.cost === undefined ? null : money(sales.cost)],
      ["Gross margin, after returns", sales.gross_margin === undefined ? null : money(sales.gross_margin)],
    ]),
  ];
  if (collections) {
    sections.push(
      lines("Collection summary", "Receipts of the day, by what they paid.", [
        ["Receipts", collections.receipt_count],
        ["Today's invoices", money(collections.today)],
        ["Old invoices", money(collections.old)],
        ["Opening balances", money(collections.opening)],
        ["Advance (no invoice yet)", money(collections.advance)],
        ["Total collected", money(collections.total)],
        ["Of this, cheques not cleared", money(collections.pending_cheques)],
        ["Returned cheques (not counted)", money(collections.returned_cheques)],
      ]),
    );
  }
  return sections;
}

function detailSections(data: DailySalesDetail): ReportSection[] {
  const { collections, representatives, invoices, receipts, returns, items, expenses, reversed } = data;
  const sections: ReportSection[] = [];

  if (collections) {
    sections.push({
      title: "Collections by method",
      empty: "Nothing collected on this day.",
      header: ["Method", "Today's invoices", "Old invoices", "Opening balances", "Advance", "Total"],
      rows: collections.by_method.map((m) => ({ key: m.name, cells: [m.name, money(m.today), money(m.old), money(m.opening), money(m.advance), money(m.total)] })),
      totals: [1, 2, 3, 4, 5],
    });
  }

  sections.push({
    title: "By representative",
    empty: "No sales or collections on this day.",
    header: ["Representative", "Invoices", "Discounts", "Cash sales", "Credit sales", "Total sales", "Returns", ...(collections ? ["Collected: today's", "Collected: old", "Advance", "Total collected"] : [])],
    rows: representatives.map((r, index) => ({
      key: `${index}-${r.name}`,
      cells: [
        r.name ?? "No representative",
        r.invoice_count,
        money(r.discounts),
        money(r.cash_sales),
        money(r.credit_sales),
        money(r.total_sales),
        money(r.returns_total),
        ...(collections ? [money(r.today), { money: num(r.old) + num(r.opening) }, money(r.advance), money(r.collected)] : []),
      ],
    })),
    totals: collections ? [1, 2, 3, 4, 5, 6, 7, 8, 9, 10] : [1, 2, 3, 4, 5, 6],
  });

  if (invoices) {
    sections.push({
      title: "Invoices",
      note: "Collected is what was paid on the day. Balance is what is unpaid now.",
      empty: "No invoices on this day.",
      header: ["Invoice", "Customer", "Representative", "Type", "Gross", "Discount", "Tax", "Total", "Collected", "Balance"],
      rows: invoices.map((i) => ({
        key: i.id,
        href: `/sales/invoices#view/${i.id}`,
        cells: [i.invoice_number, i.customer_name, i.representative ?? "", label(i.sale_type), money(i.gross), money(i.discount), money(i.tax), money(i.total), money(i.collected_today), money(i.balance_due)],
      })),
      totals: [4, 5, 6, 7, 8, 9],
    });
  }

  if (receipts) {
    sections.push({
      title: "Collections",
      note: "Old invoices are those dated before this day.",
      empty: "Nothing collected on this day.",
      header: ["Receipt", "Customer", "Representative", "Method", "Paid for", "Today's invoices", "Old invoices", "Opening balance", "Advance", "Total"],
      rows: receipts.map((r) => ({
        key: r.id,
        href: `/finance/receipts#view/${r.id}`,
        cells: [
          r.receipt_number,
          r.customer_name,
          r.representative ?? "",
          r.methods.join(", "),
          r.against.map((a) => (a.invoice_date === data.date ? a.invoice_number : `${a.invoice_number} (${date(a.invoice_date)})`)).join(", "),
          money(r.today),
          money(r.old),
          money(r.opening),
          money(r.advance),
          money(r.total),
        ],
      })),
      totals: [5, 6, 7, 8, 9],
    });
  }

  sections.push(
    {
      title: "Returns",
      empty: "No returns on this day.",
      header: ["Return", "Customer", "Representative", "Invoice", "Invoice date", "Items", "Reason", "Total"],
      rows: returns.map((r) => ({
        key: r.id,
        cells: [
          r.return_number,
          r.customer_name,
          r.representative ?? "",
          r.invoice_number ?? "No invoice",
          r.invoice_date ? date(r.invoice_date) : "",
          r.items.map((i) => `${i.name} × ${qty(num(i.quantity))} ${i.unit} (${label(i.stock_condition)})`).join(", "),
          r.reason ?? "",
          money(r.total),
        ],
      })),
      totals: [7],
    },
    {
      title: "Items",
      note: "Quantities are in the base unit; sold includes free issues. Net is sales less returns, with tax. Invoice discounts are not split over items.",
      empty: "No items sold or returned on this day.",
      header: ["Code", "Item", "Unit", "Sold", "Free", "Returned", "Item discount", "Returns", "Net"],
      rows: items.map((i) => ({
        key: i.product_code,
        cells: [i.product_code, i.product_name, i.unit, num(i.sold_quantity), num(i.free_quantity), num(i.returned_quantity), money(i.discounts), money(i.returns_total), money(i.gross_sales)],
      })),
      totals: [6, 7, 8],
    },
  );

  if (expenses) {
    sections.push({
      title: "Expenses",
      empty: "No expenses on this day.",
      header: ["Expense", "Category", "Payee", "Description", "Representative", "Paid from", "Total"],
      rows: expenses.map((e) => ({ key: e.expense_number, cells: [e.expense_number, e.category, e.payee ?? "", e.description ?? "", e.representative ?? "", e.account ?? "", money(e.total)] })),
      totals: [6],
    });
  }
  if (reversed.length > 0) {
    sections.push({
      title: "Reversed documents",
      note: "Dated on this day but reversed since. They are in no total above.",
      empty: "",
      header: ["Document", "Type", "Customer", "Representative", "Reason", "Amount"],
      rows: reversed.map((r) => ({ key: `${r.kind}-${r.id}`, cells: [r.number, label(r.kind), r.customer_name, r.representative ?? "", r.reason ?? "", money(r.total)] })),
    });
  }
  return sections;
}

export function DailySalesReportView() {
  const today = useToday();
  const issuer = useIssuer();
  const options = useFilterOptions();
  const [picked, setPicked] = useState<string | null>(null);
  const [branch, setBranch] = useState("");
  const [representative, setRepresentative] = useState("");
  const day = picked ?? today;

  const report = useQuery<DailySalesDetail>(day ? `${PATHS.reports}:daily-detail:${day}:${branch}:${representative}` : null, async () => {
    const res = await api.get<{ data: DailySalesDetail }>("reports/daily-detail", { date: day!, branch_id: branch || undefined, sales_representative_id: representative || undefined });
    return res.data;
  });

  if (!day) return <PageSkeleton />;
  const data = report.data;
  const summary = data ? summarySections(data) : [];
  const details = data ? detailSections(data) : [];
  const branches = options.data?.references.branch_id ?? [];
  const representatives = options.data?.references.sales_representative_id ?? [];
  const nameOf = (list: { value: string; label: string }[], value: string) => list.find((o) => o.value === value)?.label;
  const scope = [nameOf(branches, branch), nameOf(representatives, representative)].filter(Boolean).join(", ");

  const excel = () =>
    downloadWorkbook(
      `daily-sales-report-${day}.xlsx`,
      [...summary, ...details].map((section) => {
        const total = totalRow(section);
        return { name: section.title, header: section.header, rows: [...section.rows.map((r) => r.cells), ...(total ? [total] : [])] };
      }),
    );

  const picker = (name: string, all: string, value: string, onChange: (value: string) => void, list: { value: string; label: string }[]) =>
    list.length > 1 && (
      <Select aria-label={name} value={value} onChange={(e) => onChange(e.target.value)} className="sm:w-56">
        <option value="">{all}</option>
        {list.map((o) => (
          <option key={o.value} value={o.value}>
            {o.label}
          </option>
        ))}
      </Select>
    );

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Reports & Analytics", href: "/reports" }, { label: "Daily Sales Report" }]}
        title="Daily Sales Report"
        description="Sales, discounts, collections, returns and items of one day, in LKR. Posted documents only."
        actions={
          <>
            <Button icon={FileSpreadsheet} disabled={!data} onClick={excel}>
              Excel
            </Button>
            <Button icon={Printer} disabled={!data} onClick={() => window.print()}>
              PDF / Print
            </Button>
          </>
        }
      />
      <Card className="no-print mb-4 overflow-hidden">
        <ReportToolbar>
          <DateInput aria-label="Date" value={day} max={today ?? undefined} onChange={(e) => e.target.value && setPicked(e.target.value)} className="sm:w-40" />
          {picker("Branch", "All branches", branch, setBranch, branches)}
          {picker("Representative", "All representatives", representative, setRepresentative, representatives)}
        </ReportToolbar>
      </Card>

      <QueryGate query={report}>
        {data && (
          <>
            <KpiGrid columns={4}>
              <KpiCard label="Total sales" value={amount(num(data.sales.total_sales))} note={`Invoices: ${data.sales.invoice_count}`} icon={ShoppingCart} />
              <KpiCard label="Discounts" value={amount(num(data.sales.discounts))} icon={Percent} tone="warning" />
              <KpiCard label="Returns" value={amount(num(data.sales.returns_total))} note={`Returns: ${data.sales.return_count}`} icon={Undo2} tone="danger" />
              <KpiCard label="Today's invoices still unpaid" value={amount(num(data.sales.balance_due))} icon={Wallet} tone="warning" />
              {data.collections && (
                <>
                  <KpiCard label="Total collected" value={amount(num(data.collections.total))} note={`Receipts: ${data.collections.receipt_count}`} icon={Banknote} tone="success" />
                  <KpiCard label="Collected for today's invoices" value={amount(num(data.collections.today))} icon={Receipt} tone="success" />
                  <KpiCard label="Old collections" value={amount(num(data.collections.old) + num(data.collections.opening))} note="Old invoices and opening balances" icon={History} tone="info" />
                  <KpiCard label="Advance" value={amount(num(data.collections.advance))} note="Not set against an invoice" icon={Wallet} tone="info" />
                </>
              )}
            </KpiGrid>
            <div className="print-area print-report space-y-4">
              <div className="hidden print:block">
                <div className="text-base font-semibold">{issuer.name}</div>
                <div className="text-sm">
                  Daily sales report: {date(day)}
                  {scope && ` (${scope})`}
                </div>
              </div>
              <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-2 print:grid-cols-2">
                {summary.map((section) => (
                  <SectionCard key={section.title} section={section} />
                ))}
              </div>
              {details.map((section) => (
                <SectionCard key={section.title} section={section} />
              ))}
            </div>
          </>
        )}
      </QueryGate>
    </>
  );
}

function SectionCard({ section }: { section: ReportSection }) {
  const total = totalRow(section);
  // Narrower than other reports, so the wide tables fit beside the menu.
  const tight = "px-2.5! print:px-1!";
  // A column is right-aligned when it holds figures.
  const align = (column: number) => (section.rows.length > 0 && typeof section.rows[0].cells[column] !== "string" ? "text-right tnum" : "text-left");

  return (
    <Card className="overflow-hidden print:rounded-none print:border-0 print:shadow-none">
      <CardHeader title={section.title} description={section.note} className="print:break-after-avoid print:px-1 print:py-1" />
      {section.rows.length === 0 ? (
        <p className="px-4 py-6 text-center text-[13px] text-fg-muted print:break-before-avoid print:py-1 print:text-left">{section.empty}</p>
      ) : (
        <div className={reportTable.scroll}>
          <table className={reportTable.table}>
            <caption className="sr-only">{section.title}</caption>
            <thead>
              <tr>
                {section.header.map((name, column) => (
                  <th key={name} scope="col" className={`${reportTable.head} ${tight} tracking-normal! print:text-[9px] ${align(column)}`}>
                    {name}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {section.rows.map((row) => (
                <tr key={row.key} className={reportTable.row}>
                  {row.cells.map((value, column) => (
                    <td key={section.header[column]} className={`${reportTable.cell} ${tight} ${align(column)}`}>
                      {column === 0 && row.href ? (
                        <Link href={row.href} className="whitespace-nowrap text-accent hover:underline">
                          {text(value)}
                        </Link>
                      ) : (
                        text(value)
                      )}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
            {/* As a plain row group the grand total prints once, not at the foot of every page. */}
            {total && (
              <tfoot className="print:table-row-group">
                <tr>
                  {total.map((value, column) => (
                    <td key={section.header[column]} className={`${reportTable.foot} ${tight} ${align(column)}`}>
                      {text(value)}
                    </td>
                  ))}
                </tr>
              </tfoot>
            )}
          </table>
        </div>
      )}
    </Card>
  );
}
