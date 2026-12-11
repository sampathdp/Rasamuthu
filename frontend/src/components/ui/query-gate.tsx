"use client";

import { RefreshCw } from "lucide-react";
import type { ReactNode } from "react";
import { errorMessage } from "@/lib/api/client";
import { Button } from "./button";
import { Notice, PageSkeleton } from "./states";

/** Shows a skeleton while the first response loads and an error with Retry if it fails. */
export function QueryGate({
  query,
  children,
  rows,
}: {
  query: { data: unknown; error: unknown; loading: boolean; refetch: () => Promise<void> };
  children: ReactNode;
  rows?: number;
}) {
  if (query.data === undefined && query.error) {
    return (
      <Notice tone="danger" title="Could not load data">
        <p>{errorMessage(query.error)}</p>
        <Button size="sm" className="mt-2" icon={RefreshCw} onClick={() => void query.refetch()}>
          Retry
        </Button>
      </Notice>
    );
  }
  if (query.data === undefined) return <PageSkeleton rows={rows} />;
  return <>{children}</>;
}
