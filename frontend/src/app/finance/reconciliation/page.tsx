import type { Metadata } from "next";
import { ReconciliationView } from "@/features/banking/reconciliation-view";

export const metadata: Metadata = { title: "Bank Reconciliation" };

export default function Page() {
  return <ReconciliationView />;
}
