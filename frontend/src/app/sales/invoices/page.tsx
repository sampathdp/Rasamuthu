import type { Metadata } from "next";
import { InvoicesView } from "@/features/invoices/invoices-view";

export const metadata: Metadata = { title: "Sales Invoices" };

export default function Page() {
  return <InvoicesView />;
}
