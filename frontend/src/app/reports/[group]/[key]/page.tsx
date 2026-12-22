import type { Metadata } from "next";
import { Suspense } from "react";
import { PageSkeleton } from "@/components/ui/states";
import { ReportRoute } from "@/features/reports/analytics/report-view";

export const metadata: Metadata = { title: "Report" };

// Static export: one placeholder page ("_/_") is built and Apache serves it for every report;
// the real report is read from the address in the browser.
export function generateStaticParams() {
  return [{ group: "_", key: "_" }];
}

export default function Page() {
  return (
    <Suspense fallback={<PageSkeleton />}>
      <ReportRoute />
    </Suspense>
  );
}
