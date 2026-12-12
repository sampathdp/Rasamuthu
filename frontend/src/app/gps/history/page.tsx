import type { Metadata } from "next";
import { GpsHistoryView } from "@/features/gps/gps-views";

export const metadata: Metadata = { title: "GPS Route History" };

export default function Page() {
  return <GpsHistoryView />;
}
