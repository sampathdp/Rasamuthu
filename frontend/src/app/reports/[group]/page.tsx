import type { Metadata } from "next";
import { ReportGroupView } from "@/features/reports/analytics/dashboard-view";

export const metadata: Metadata = { title: "Reports" };

// The address is only known when the page is asked for, so nothing is prerendered ahead of it.
export const instant = false;

export default async function Page({ params }: PageProps<"/reports/[group]">) {
  const { group } = await params;

  return <ReportGroupView group={group} />;
}
