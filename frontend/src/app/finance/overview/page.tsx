import type { Metadata } from "next";
import { FinancialOverviewView } from "@/features/reports/reports-views";

export const metadata: Metadata = { title: "Financial Overview" };

export default function Page() {
  return <FinancialOverviewView />;
}
