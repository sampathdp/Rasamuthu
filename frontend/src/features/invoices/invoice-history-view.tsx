"use client";

import { useRouter } from "next/navigation";
import { InvoiceList } from "./invoices-view";

/** Posted invoices only. Opening a row or creating an invoice moves to the Sales Invoices screen. */
export function InvoiceHistoryView() {
  const router = useRouter();
  return <InvoiceList mode="history" go={(h) => router.push(`/sales/invoices${h ? `#${h}` : ""}`)} />;
}
