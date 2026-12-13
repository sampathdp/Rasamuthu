import type { Metadata } from "next";
import { AuditLogView } from "@/features/admin/audit-log-view";

export const metadata: Metadata = { title: "Audit Log" };

export default function Page() {
  return <AuditLogView />;
}
