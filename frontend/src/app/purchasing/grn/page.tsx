import type { Metadata } from "next";
import { GrnView } from "@/features/grn/grn-view";

export const metadata: Metadata = { title: "Goods Received Notes" };

export default function Page() {
  return <GrnView />;
}
