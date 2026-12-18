import type { Metadata } from "next";
import { DepositsView } from "@/features/banking/deposits-view";

export const metadata: Metadata = { title: "Bank Deposits" };

export default function Page() {
  return <DepositsView />;
}
