import type { Metadata } from "next";
import { StockMovementsView } from "@/features/inventory/inventory-views";

export const metadata: Metadata = { title: "Stock Movements" };

export default function Page() {
  return <StockMovementsView />;
}
