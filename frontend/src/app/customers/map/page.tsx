import type { Metadata } from "next";
import { CustomerMapView } from "@/features/customers/customer-map-view";

export const metadata: Metadata = { title: "Customer Map" };

export default function Page() {
  return <CustomerMapView />;
}
