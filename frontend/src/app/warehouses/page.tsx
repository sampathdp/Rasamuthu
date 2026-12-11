import type { Metadata } from "next";
import { WarehousesView } from "@/features/masters/masters-views";

export const metadata: Metadata = { title: "Warehouses" };

export default function Page() {
  return <WarehousesView />;
}
