import type { Metadata } from "next";
import { DailyCashSummaryView } from "@/features/reports/cash-book-views";

export const metadata: Metadata = { title: "Daily Cash Summary" };

export default function Page() {
  return <DailyCashSummaryView />;
}
