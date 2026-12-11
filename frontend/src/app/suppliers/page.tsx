import type { Metadata } from "next";
import { SuppliersView } from "@/features/masters/masters-views";

export const metadata: Metadata = { title: "Suppliers" };

export default function Page() {
  return <SuppliersView />;
}
