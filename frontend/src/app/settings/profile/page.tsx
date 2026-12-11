import type { Metadata } from "next";
import { ProfileSettingsView } from "@/features/settings/settings-views";

export const metadata: Metadata = { title: "User Profile" };

export default function Page() {
  return <ProfileSettingsView />;
}
