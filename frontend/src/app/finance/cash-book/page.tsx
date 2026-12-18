import type { Metadata } from "next";
import { CashBookView } from "@/features/reports/cash-book-views";

export const metadata: Metadata = { title: "Cash Book" };

export default function Page() {
  return <CashBookView kind="cash" />;
}
