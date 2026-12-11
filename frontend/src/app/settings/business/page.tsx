import type { Metadata } from "next";
import { BusinessSettingsView } from "@/features/settings/settings-views";

export const metadata: Metadata = { title: "Business Information" };

export default function Page() {
  return <BusinessSettingsView />;
}
