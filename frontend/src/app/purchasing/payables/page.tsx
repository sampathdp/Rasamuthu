import type { Metadata } from "next";
import { PayablesView } from "@/features/supplier-finance/payables-view";

export const metadata: Metadata = { title: "Supplier Payables" };

export default function Page() {
  return <PayablesView />;
}
