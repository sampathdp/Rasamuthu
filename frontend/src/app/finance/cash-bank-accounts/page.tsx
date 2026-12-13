import type { Metadata } from "next";
import { CashBankAccountsView } from "@/features/collections/cash-bank-accounts-view";

export const metadata: Metadata = { title: "Cash & Bank Accounts" };

export default function Page() {
  return <CashBankAccountsView />;
}
