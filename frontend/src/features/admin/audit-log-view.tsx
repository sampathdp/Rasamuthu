"use client";

import { ScrollText } from "lucide-react";
import { useEffect, useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, Pagination, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput, Select } from "@/components/ui/form";
import { Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { useList } from "@/lib/api/resources";
import type { User } from "@/lib/api/types";
import { dateTime, int, label } from "@/lib/format";
import { useSession } from "@/lib/session";

export interface AuditLogEntry {
  id: string;
  event: string;
  module: string;
  subject_type: string | null;
  description: string | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  user: string | null;
  user_detail: { id: string; username: string; name: string } | null;
  ip_address: string | null;
  request_id: string | null;
  created_at: string;
}

interface AuditPage {
  rows: AuditLogEntry[];
  total: number;
  lastPage: number;
  modules: string[];
  events: string[];
}

interface Filters {
  module: string;
  event: string;
  user_id: string;
  search: string;
  date_from: string;
  date_to: string;
}

const EMPTY: Filters = { module: "", event: "", user_id: "", search: "", date_from: "", date_to: "" };

/** Audit values are stored as JSON; show scalars as text and anything else as compact JSON. */
function show(value: unknown): string {
  if (value === null || value === undefined) return "—";
  if (typeof value === "string") return value === "" ? "(empty)" : value;
  if (typeof value === "number" || typeof value === "boolean") return String(value);
  return JSON.stringify(value);
}

function Changes({ entry }: { entry: AuditLogEntry }) {
  const keys = [...new Set([...Object.keys(entry.old_values ?? {}), ...Object.keys(entry.new_values ?? {})])];
  if (keys.length === 0) return <p className="text-[13px] text-fg-muted">No field values were recorded for this event.</p>;
  const hasOld = entry.old_values !== null;
  const hasNew = entry.new_values !== null;
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <table className="w-full text-[12px]">
        <thead>
          <tr className="border-b border-border bg-surface-2/70 text-left text-[11px] uppercase tracking-wider text-fg-subtle">
            <th scope="col" className="px-3 py-2">Field</th>
            {hasOld && <th scope="col" className="px-3 py-2">Before</th>}
            {hasNew && <th scope="col" className="px-3 py-2">After</th>}
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {keys.map((k) => (
            <tr key={k}>
              <td className="px-3 py-2 font-mono text-fg-muted">{k}</td>
              {hasOld && <td className="break-all px-3 py-2">{show(entry.old_values?.[k])}</td>}
              {hasNew && <td className="break-all px-3 py-2">{show(entry.new_values?.[k])}</td>}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Read-only, filterable view of the audit trail (newest first, paged on the server). */
export function AuditLogView() {
  const { can } = useSession();
  const users = useList<User>("users", undefined, can("users.view"));
  const [filters, setFilters] = useState<Filters>(EMPTY);
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);
  const [viewing, setViewing] = useState<AuditLogEntry | null>(null);

  // Search waits for a pause in typing so every keystroke does not hit the server.
  useEffect(() => {
    const t = setTimeout(() => {
      setFilters((f) => (f.search === search.trim() ? f : { ...f, search: search.trim() }));
      setPage(1);
    }, 350);
    return () => clearTimeout(t);
  }, [search]);

  const set = (key: keyof Filters, value: string) => {
    setFilters((f) => ({ ...f, [key]: value }));
    setPage(1);
  };

  const query = { ...filters, page, per_page: perPage };
  const logs = useQuery<AuditPage>(`audit-logs:${JSON.stringify(query)}`, async () => {
    const params = Object.fromEntries(Object.entries(query).filter(([, v]) => v !== ""));
    const res = await api.get<{ data: AuditLogEntry[]; meta: { total: number; last_page: number; modules: string[]; events: string[] } }>("audit-logs", params);
    return { rows: res.data, total: res.meta.total, lastPage: res.meta.last_page, modules: res.meta.modules, events: res.meta.events };
  });

  const result = logs.data;
  const dirty = JSON.stringify(filters) !== JSON.stringify(EMPTY) || search !== "";

  const columns: Column<AuditLogEntry>[] = [
    { key: "when", header: "When", cell: (e) => <span className="tnum whitespace-nowrap">{dateTime(e.created_at)}</span>, width: "170px" },
    { key: "user", header: "User", cell: (e) => e.user_detail?.name ?? e.user ?? <span className="text-fg-subtle">System</span> },
    { key: "module", header: "Module", cell: (e) => <Badge>{label(e.module)}</Badge>, hideBelow: "sm" },
    { key: "event", header: "Event", cell: (e) => <span className="font-mono text-[12px]">{e.event}</span> },
    { key: "description", header: "Description", cell: (e) => <span className="line-clamp-2 text-fg-muted">{e.description ?? "—"}</span>, hideBelow: "md" },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Settings" }, { label: "Audit Log" }]}
        title="Audit Log"
        description="Who changed what, and when. Records cannot be edited or deleted."
      />
      <Card>
        <Toolbar right={result ? <span className="tnum">{int(result.total)} records</span> : undefined}>
          <SearchInput value={search} onChange={setSearch} placeholder="Search descriptions…" className="sm:w-64" label="Search audit descriptions" />
          <Select aria-label="Filter by module" value={filters.module} onChange={(e) => set("module", e.target.value)} className="sm:w-40">
            <option value="">Any module</option>
            {(result?.modules ?? []).map((m) => (
              <option key={m} value={m}>
                {label(m)}
              </option>
            ))}
          </Select>
          <Select aria-label="Filter by event" value={filters.event} onChange={(e) => set("event", e.target.value)} className="sm:w-44">
            <option value="">Any event</option>
            {(result?.events ?? []).map((ev) => (
              <option key={ev} value={ev}>
                {ev}
              </option>
            ))}
          </Select>
          {can("users.view") && (
            <Select aria-label="Filter by user" value={filters.user_id} onChange={(e) => set("user_id", e.target.value)} className="sm:w-44">
              <option value="">Any user</option>
              {(users.data ?? []).map((u) => (
                <option key={u.id} value={u.id}>
                  {u.name} ({u.username})
                </option>
              ))}
            </Select>
          )}
          <DateInput aria-label="From date" value={filters.date_from} max={filters.date_to || undefined} onChange={(e) => set("date_from", e.target.value)} className="sm:w-40" />
          <DateInput aria-label="To date" value={filters.date_to} min={filters.date_from || undefined} onChange={(e) => set("date_to", e.target.value)} className="sm:w-40" />
          {dirty && (
            <Button
              size="sm"
              onClick={() => {
                setFilters(EMPTY);
                setSearch("");
                setPage(1);
              }}
            >
              Clear
            </Button>
          )}
        </Toolbar>
        <QueryGate query={logs}>
          <DataTable
            rows={result?.rows ?? []}
            columns={columns}
            rowKey={(e) => e.id}
            onRowClick={setViewing}
            paginate={false}
            caption="Audit log"
            empty={<EmptyState icon={ScrollText} title="No audit records match" description="Try a wider date range or clear the filters." />}
          />
          {result && result.total > 0 && (
            <Pagination
              page={page}
              pages={Math.max(1, result.lastPage)}
              total={result.total}
              pageSize={perPage}
              onPage={setPage}
              onPageSize={(n) => {
                setPerPage(n);
                setPage(1);
              }}
            />
          )}
        </QueryGate>
      </Card>

      <Drawer
        open={!!viewing}
        onClose={() => setViewing(null)}
        title={viewing ? viewing.description ?? viewing.event : ""}
        subtitle={viewing ? dateTime(viewing.created_at) : undefined}
        badges={
          viewing ? (
            <>
              <Badge>{label(viewing.module)}</Badge>
              <Badge tone="info">{viewing.event}</Badge>
            </>
          ) : undefined
        }
      >
        {viewing && (
          <div className="space-y-6">
            <DetailList
              items={[
                ["User", viewing.user_detail ? `${viewing.user_detail.name} (${viewing.user_detail.username})` : viewing.user ?? "System"],
                ["Record type", viewing.subject_type ?? "—"],
                ["IP address", viewing.ip_address ?? "—"],
                ["Request ID", <span key="r" className="font-mono text-[12px]">{viewing.request_id ?? "—"}</span>],
              ]}
            />
            <div>
              <h3 className="eyebrow mb-2">Changes</h3>
              <Changes entry={viewing} />
            </div>
          </div>
        )}
      </Drawer>
    </>
  );
}
