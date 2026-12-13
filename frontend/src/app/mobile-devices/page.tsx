import type { Metadata } from "next";
import { MobileDevicesView } from "@/features/devices/devices-view";

export const metadata: Metadata = { title: "Mobile Devices" };

export default function Page() {
  return <MobileDevicesView />;
}
