import type { Metadata } from "next";
import { InvoicesView } from "@/features/supplier-finance/invoices-view";

export const metadata: Metadata = { title: "Supplier Invoices" };

export default function Page() {
  return <InvoicesView />;
}
