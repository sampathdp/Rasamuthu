import type { Metadata } from "next";
import { FinancialYearsView } from "@/features/accounting/financial-years-view";

export const metadata: Metadata = { title: "Financial Years" };

export default function Page() {
  return <FinancialYearsView />;
}
