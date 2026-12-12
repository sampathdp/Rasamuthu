import type { Metadata } from "next";
import { GpsMonitorView } from "@/features/gps/gps-views";

export const metadata: Metadata = { title: "GPS Tracking" };

export default function Page() {
  return <GpsMonitorView />;
}
