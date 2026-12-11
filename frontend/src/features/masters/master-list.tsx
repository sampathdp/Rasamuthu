"use client";

import { Info, type LucideIcon } from "lucide-react";
import { useMemo, useState, type ReactNode } from "react";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { SearchInput, Select } from "@/components/ui/form";
import { Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";

/** Generic searchable, view-only master data list with a detail drawer. */
export function MasterList<T extends { id: string }>({
  title,
  description,
  icon,
  rows,
  columns,
  searchText,
  searchPlaceholder,
  detailTitle,
  detailSubtitle,
  detailBadges,
  detail,
  stats,
  initialSort,
  query,
  statusOf,
}: {
  title: string;
  description: string;
  icon: LucideIcon;
  rows: T[];
  columns: Column<T>[];
  searchText: (r: T) => string;
  searchPlaceholder: string;
  detailTitle: (r: T) => ReactNode;
  detailSubtitle?: (r: T) => ReactNode;
  detailBadges?: (r: T) => ReactNode;
  detail: (r: T) => { items: [ReactNode, ReactNode][]; extra?: ReactNode };
  stats?: ReactNode;
  initialSort?: { key: string; dir: "asc" | "desc" };
  /** The list's query, for loading and error states. */
  query: { data: unknown; error: unknown; loading: boolean; refetch: () => Promise<void> };
  /** "active" / "inactive" for the status filter; omit when the record has no status. */
  statusOf?: (r: T) => string;
}) {
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [viewId, setViewId] = useState<string | null>(null);
  const hasStatus = Boolean(statusOf);

  const filtered = useMemo(() => {
    const t = q.trim().toLowerCase();
    return rows.filter((r) => (!t || searchText(r).toLowerCase().includes(t)) && (!status || statusOf?.(r) === status));
  }, [rows, q, status, searchText, statusOf]);

  const viewing = viewId ? rows.find((r) => r.id === viewId) : undefined;
  const d = viewing ? detail(viewing) : null;

  return (
    <>
      <PageHeader crumbs={[{ label: "Master Data" }, { label: title }]} title={title} description={description} />
      <QueryGate query={query}>
      {stats}
      <Card>
        <Toolbar right={<span className="tnum">{filtered.length} of {rows.length}</span>}>
          <SearchInput value={q} onChange={setQ} placeholder={searchPlaceholder} className="sm:w-72" label={`Search ${title.toLowerCase()}`} />
          {hasStatus && (
            <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
              <option value="">Any status</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </Select>
          )}
        </Toolbar>
        <DataTable
          rows={filtered}
          columns={columns}
          rowKey={(r) => r.id}
          onRowClick={(r) => setViewId(r.id)}
          initialSort={initialSort}
          caption={title}
          empty={<EmptyState icon={icon} title="No records match" description="Try a different search or clear the status filter." />}
        />
      </Card>
      <Notice tone="info" icon={Info} className="mt-3">
        Read-only view of the ERP records. Changes to this list are made by an administrator in the ERP back office.
      </Notice>
      </QueryGate>

      <Drawer
        open={!!viewing}
        onClose={() => setViewId(null)}
        title={viewing ? detailTitle(viewing) : ""}
        subtitle={viewing && detailSubtitle ? detailSubtitle(viewing) : undefined}
        badges={viewing && detailBadges ? detailBadges(viewing) : undefined}
      >
        {d && (
          <div className="space-y-6">
            <DetailList items={d.items} />
            {d.extra}
          </div>
        )}
      </Drawer>
    </>
  );
}
