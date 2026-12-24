import type { Metadata } from "next";
import { OpeningStockView } from "@/features/inventory/opening-stock-view";

export const metadata: Metadata = { title: "Opening Stock" };

export default function Page() {
  return <OpeningStockView />;
}
