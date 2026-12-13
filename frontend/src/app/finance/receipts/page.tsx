import type { Metadata } from "next";
import { ReceiptsView } from "@/features/collections/receipts-view";

export const metadata: Metadata = { title: "Customer Receipts" };

export default function Page() {
  return <ReceiptsView />;
}
