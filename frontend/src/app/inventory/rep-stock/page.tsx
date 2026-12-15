import type { Metadata } from "next";
import { RepStockDashboard } from "@/features/loading-sheets/rep-stock-dashboard";

export const metadata: Metadata = { title: "Representative Stock" };

export default function Page() {
  return <RepStockDashboard />;
}
