import type { Metadata } from "next";
import { ProductionView } from "@/features/production/production-view";

export const metadata: Metadata = { title: "Production Entries" };

export default function Page() {
  return <ProductionView />;
}
