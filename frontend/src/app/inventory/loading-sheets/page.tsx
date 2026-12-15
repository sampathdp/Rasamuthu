import type { Metadata } from "next";
import { LoadingSheetsView } from "@/features/loading-sheets/loading-sheets-view";

export const metadata: Metadata = { title: "Loading Sheets" };

export default function Page() {
  return <LoadingSheetsView />;
}
