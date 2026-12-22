import type { Metadata } from "next";
import { Suspense } from "react";
import { PageSkeleton } from "@/components/ui/states";
import { ReportGroupRoute } from "@/features/reports/analytics/dashboard-view";

export const metadata: Metadata = { title: "Reports" };

// Static export: one placeholder page ("_") is built and Apache serves it for every group;
// the real group is read from the address in the browser.
export function generateStaticParams() {
  return [{ group: "_" }];
}

export default function Page() {
  return (
    <Suspense fallback={<PageSkeleton />}>
      <ReportGroupRoute />
    </Suspense>
  );
}
