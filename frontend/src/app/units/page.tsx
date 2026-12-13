import type { Metadata } from "next";
import { UnitsView } from "@/features/masters/masters-views";

export const metadata: Metadata = { title: "Units of Measure" };

export default function Page() {
  return <UnitsView />;
}
