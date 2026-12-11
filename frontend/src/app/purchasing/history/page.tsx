import type { Metadata } from "next";
import { PurchaseHistoryView } from "@/features/reports/reports-views";

export const metadata: Metadata = { title: "Purchase History" };

export default function Page() {
  return <PurchaseHistoryView />;
}
