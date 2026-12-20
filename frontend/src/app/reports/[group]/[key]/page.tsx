import type { Metadata } from "next";
import { Suspense } from "react";
import { PageSkeleton } from "@/components/ui/states";
import { ReportView } from "@/features/reports/analytics/report-view";

export const metadata: Metadata = { title: "Report" };

// The address is only known when the page is asked for, so nothing is prerendered ahead of it.
export const instant = false;

export default async function Page({ params }: PageProps<"/reports/[group]/[key]">) {
  const { key } = await params;

  return (
    <Suspense fallback={<PageSkeleton />}>
      <ReportView reportKey={key} />
    </Suspense>
  );
}
