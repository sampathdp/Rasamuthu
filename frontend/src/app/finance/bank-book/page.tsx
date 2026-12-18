import type { Metadata } from "next";
import { CashBookView } from "@/features/reports/cash-book-views";

export const metadata: Metadata = { title: "Bank Book" };

export default function Page() {
  return <CashBookView kind="bank" />;
}
