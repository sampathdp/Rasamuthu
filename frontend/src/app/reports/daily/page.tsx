import type { Metadata } from "next";
import { DailySalesReportView } from "@/features/reports/daily-sales-report-view";

export const metadata: Metadata = { title: "Daily Sales Report" };

export default function Page() {
  return <DailySalesReportView />;
}
