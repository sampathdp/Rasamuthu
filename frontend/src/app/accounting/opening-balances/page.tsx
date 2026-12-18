import type { Metadata } from "next";
import { OpeningBalancesView } from "@/features/accounting/opening-balances-view";

export const metadata: Metadata = { title: "Opening Balances" };

export default function Page() {
  return <OpeningBalancesView />;
}
