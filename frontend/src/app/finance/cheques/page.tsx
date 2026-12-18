import type { Metadata } from "next";
import { ChequesView } from "@/features/banking/cheques-view";

export const metadata: Metadata = { title: "Cheque Register" };

export default function Page() {
  return <ChequesView />;
}
