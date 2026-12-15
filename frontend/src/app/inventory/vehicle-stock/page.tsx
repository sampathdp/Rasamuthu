import type { Metadata } from "next";
import { VehicleStockDashboard } from "@/features/loading-sheets/vehicle-stock-dashboard";

export const metadata: Metadata = { title: "Vehicle Stock" };

export default function Page() {
  return <VehicleStockDashboard />;
}
