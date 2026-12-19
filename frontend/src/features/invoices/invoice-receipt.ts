/* 80mm thermal receipt for a sales invoice.
 *
 * Printed from a hidden iframe so the receipt carries its own @page size (80mm roll,
 * no margins) without touching the A4 print rules of the main page. Every figure is
 * the server's; nothing is recalculated here except the item and quantity counts. */

import type { Branch, Company, SalesInvoice } from "@/lib/api/types";
import { COMPANY_NAME } from "@/lib/config";
import { amount, date, dateTime, num, qty } from "@/lib/format";

const esc = (value: string | null | undefined): string =>
  (value ?? "").replace(/[&<>"']/g, (ch) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[ch] ?? ch);

const row = (left: string, right: string, cls = "") => `<div class="row ${cls}"><span>${left}</span><span>${right}</span></div>`;

export function receiptHtml(invoice: SalesInvoice, company: Company | null | undefined, headOffice: Branch | undefined): string {
  // A branch with its own registered name prints as that business.
  const own = invoice.branch?.legal_name ? invoice.branch : undefined;
  const branch: Record<string, unknown> | undefined = own ? { ...own } : headOffice;
  const name = own?.legal_name || company?.trading_name || company?.legal_name || COMPANY_NAME;
  const text = (v: unknown) => (typeof v === "string" && v.trim() ? v.trim() : "");
  const source: Record<string, unknown> | undefined = branch ?? (company as Record<string, unknown> | null | undefined) ?? undefined;
  const address = [source?.address_line1, source?.address_line2, source?.city].map(text).filter(Boolean).join(", ");
  const phone = text(branch?.phone) || (own ? "" : text(company?.phone));
  const vat = text(own?.vat_registration_number);
  const credit = invoice.sale_type === "credit";
  const items = invoice.items ?? [];
  const discount = num(invoice.discount_total);
  const tax = num(invoice.tax_total);
  const totalQty = items.reduce((sum, l) => sum + num(l.quantity), 0);
  const issued = invoice.posted_at ? dateTime(invoice.posted_at) : date(invoice.invoice_date);
  const draft = invoice.status !== "posted";

  const lines = items
    .map((l) => {
      const disc = num(l.discount_amount);
      return `
      <div class="item">
        <div class="item-name">${l.line_number}. ${esc(l.product_name ?? l.product_code ?? "Item")}${l.is_free_issue ? " <b>(FREE)</b>" : ""}</div>
        <div class="item-calc">
          <span class="c-qty">${qty(num(l.quantity))}</span>
          <span class="c-price">${amount(num(l.unit_price))}</span>
          <span class="c-disc">${disc ? amount(disc) : "-"}</span>
          <span class="c-total">${amount(num(l.line_total))}</span>
        </div>
      </div>`;
    })
    .join("");

  return `<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>${esc(invoice.invoice_number)}</title>
<style>
  @page { size: 80mm auto; margin: 0; }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body { width: 80mm; background: #fff; color: #000; }
  body { padding: 3mm 4mm 6mm; font: 600 11.5px/1.35 Arial, Helvetica, sans-serif; font-variant-numeric: tabular-nums;
         -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .center { text-align: center; }
  .brand { font-size: 19px; font-weight: 800; letter-spacing: .5px; text-transform: uppercase; line-height: 1.15; }
  .sub { font-size: 10.5px; font-weight: 500; }
  .title { margin: 6px 0 5px; padding: 4px 0; background: #000; color: #fff; text-align: center;
           font-size: 14px; font-weight: 800; letter-spacing: 2px; }
  .rule { border-top: 1px dashed #000; margin: 5px 0; }
  .rule.solid { border-top: 1.5px solid #000; }
  .row { display: flex; justify-content: space-between; gap: 8px; }
  .row > span:first-child { white-space: nowrap; }
  .row > span:last-child { text-align: right; font-weight: 700; }
  .meta .row { padding: 1px 0; }
  .head, .item-calc { display: grid; grid-template-columns: 12mm 1fr 15mm 19mm; gap: 2px; }
  .head { font-size: 10px; font-weight: 800; text-transform: uppercase; }
  .head span:not(:first-child), .item-calc span:not(:first-child) { text-align: right; }
  .item { padding: 3px 0; border-bottom: 1px dotted #888; }
  .item:last-child { border-bottom: 0; }
  .item-name { font-weight: 700; }
  .item-calc { font-weight: 500; }
  .c-total { font-weight: 800; }
  .totals .row { padding: 1px 0; }
  .grand { margin-top: 3px; padding: 5px 0; border-top: 2px solid #000; border-bottom: 2px solid #000;
           font-size: 17px; font-weight: 800; }
  .grand > span:last-child { font-weight: 800; }
  .due { font-size: 13px; }
  .draft { margin-top: 4px; border: 2px solid #000; padding: 2px; text-align: center; font-weight: 800; letter-spacing: 1px; }
  .sign { margin-top: 26px; border-top: 1px dotted #000; padding-top: 2px; text-align: center; font-size: 10.5px; }
  .thanks { margin-top: 10px; font-size: 13px; font-weight: 800; }
  .foot { margin-top: 3px; font-size: 9.5px; font-weight: 500; }
</style></head>
<body>
  <div class="center">
    <div class="brand">${esc(name)}</div>
    ${address ? `<div class="sub">${esc(address)}</div>` : ""}
    ${phone ? `<div class="sub">Tel: ${esc(phone)}</div>` : ""}
    ${vat ? `<div class="sub">VAT No: ${esc(vat)}</div>` : ""}
    ${!own && company?.email ? `<div class="sub">${esc(company.email)}</div>` : ""}
  </div>

  <div class="title">${credit ? "CREDIT INVOICE" : "CASH INVOICE"}</div>

  <div class="meta">
    ${row("Invoice No", esc(invoice.invoice_number))}
    ${row("Date", esc(issued))}
    ${row("Customer", esc(invoice.customer?.name ?? "-"))}
    ${invoice.sales_representative ? row("Sales Rep", esc(invoice.sales_representative.name)) : ""}
    ${credit ? row("Due Date", esc(date(invoice.due_date))) : ""}
  </div>

  <div class="rule solid"></div>
  <div class="head"><span>Qty</span><span>Price</span><span>Disc</span><span>Amount</span></div>
  <div class="rule solid"></div>
  ${lines}
  <div class="rule solid"></div>

  <div class="totals">
    ${row(`Items: ${items.length}`, `Qty: ${qty(totalQty)}`)}
    <div class="rule"></div>
    ${row("Sub Total", amount(num(invoice.gross_total)))}
    ${discount ? row("Discount", `-${amount(discount)}`) : ""}
    ${tax ? row(invoice.prices_include_tax ? "Tax (incl.)" : "Tax", amount(tax)) : ""}
    ${row("TOTAL (LKR)", amount(num(invoice.grand_total)), "grand")}
    ${num(invoice.amount_credited) ? row("Returns", `-${amount(num(invoice.amount_credited))}`) : ""}
    ${num(invoice.amount_credited) ? row("NET", amount(num(invoice.grand_total) - num(invoice.amount_credited)), "due") : ""}
    ${credit && num(invoice.amount_paid) ? row("Paid", amount(num(invoice.amount_paid))) : ""}
    ${credit && invoice.status === "posted" ? row("Balance Due", amount(num(invoice.balance_due)), "due") : ""}
  </div>
  ${draft ? `<div class="draft">${invoice.status === "draft" ? "DRAFT - NOT POSTED" : invoice.status.toUpperCase()}</div>` : ""}
  ${invoice.notes ? `<div class="rule"></div><div class="sub">Note: ${esc(invoice.notes)}</div>` : ""}

  <div class="sign">Customer Signature</div>
  <div class="center thanks">Thank You! Come Again</div>
  <div class="center foot">Printed ${esc(dateTime(new Date().toISOString()))}</div>
</body></html>`;
}

/** Prints the receipt through the browser's print dialog (pick the 80mm thermal printer). */
export function printReceipt(html: string): void {
  const frame = document.createElement("iframe");
  frame.setAttribute("aria-hidden", "true");
  frame.style.cssText = "position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden";
  document.body.appendChild(frame);
  const doc = frame.contentDocument;
  const win = frame.contentWindow;
  if (!doc || !win) {
    frame.remove();
    return;
  }
  doc.open();
  doc.write(html);
  doc.close();
  const cleanup = () => setTimeout(() => frame.remove(), 500);
  win.addEventListener("afterprint", cleanup, { once: true });
  setTimeout(() => {
    win.focus();
    win.print();
    setTimeout(() => frame.isConnected && frame.remove(), 60_000);
  }, 150);
}
