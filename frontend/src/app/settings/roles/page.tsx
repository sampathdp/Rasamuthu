import type { Metadata } from "next";
import { RolesView } from "@/features/admin/roles-view";

export const metadata: Metadata = { title: "Roles & Permissions" };

export default function Page() {
  return <RolesView />;
}
