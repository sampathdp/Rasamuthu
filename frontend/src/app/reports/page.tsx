import type { Metadata } from "next";
import { Suspense } from "react";
import { PageSkeleton } from "@/components/ui/states";
import { ReportsDashboardView } from "@/features/reports/analytics/dashboard-view";

export const metadata: Metadata = { title: "Reports Dashboard" };

export default function Page() {
  return (
    <Suspense fallback={<PageSkeleton />}>
      <ReportsDashboardView />
    </Suspense>
  );
}
