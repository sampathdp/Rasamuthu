import type { Metadata } from "next";
import { OutstandingView } from "@/features/reports/reports-views";

export const metadata: Metadata = { title: "Customer Outstanding" };

export default function Page() {
  return <OutstandingView />;
}
