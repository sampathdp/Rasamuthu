import type { Metadata } from "next";
import { SalesRepsView } from "@/features/masters/masters-views";

export const metadata: Metadata = { title: "Sales Representatives" };

export default function Page() {
  return <SalesRepsView />;
}
