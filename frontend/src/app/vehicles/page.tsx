import type { Metadata } from "next";
import { VehiclesView } from "@/features/masters/masters-views";

export const metadata: Metadata = { title: "Vehicles" };

export default function Page() {
  return <VehiclesView />;
}
