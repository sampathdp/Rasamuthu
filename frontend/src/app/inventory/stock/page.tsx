import type { Metadata } from "next";
import { StockOverviewView } from "@/features/inventory/inventory-views";

export const metadata: Metadata = { title: "Stock Overview" };

export default function Page() {
  return <StockOverviewView />;
}
