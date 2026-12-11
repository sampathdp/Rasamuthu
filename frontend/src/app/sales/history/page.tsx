import type { Metadata } from "next";
import { InvoiceHistoryView } from "@/features/invoices/invoice-history-view";

export const metadata: Metadata = { title: "Invoice History" };

export default function Page() {
  return <InvoiceHistoryView />;
}
