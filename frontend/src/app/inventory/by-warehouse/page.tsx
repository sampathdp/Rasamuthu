import type { Metadata } from "next";
import { StockByWarehouseView } from "@/features/inventory/inventory-views";

export const metadata: Metadata = { title: "Stock by Warehouse" };

export default function Page() {
  return <StockByWarehouseView />;
}
