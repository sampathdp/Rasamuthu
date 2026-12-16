import type { Metadata } from "next";
import { SalesSummaryView } from "@/features/reports/sales-summary-view";

export const metadata: Metadata = { title: "Sales Summary" };

export default function Page() {
  return <SalesSummaryView />;
}
