import type { Metadata } from "next";
import { PaymentsView } from "@/features/supplier-finance/payments-view";

export const metadata: Metadata = { title: "Supplier Payments" };

export default function Page() {
  return <PaymentsView />;
}
