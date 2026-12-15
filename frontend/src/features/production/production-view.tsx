"use client";

import { Boxes, Eye, Factory, FileClock, Pencil, Plus, Send } from "lucide-react";
import { useMemo, useState } from "react";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput, Select } from "@/components/ui/form";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { api, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useWarehouses } from "@/lib/api/resources";
import type { ProductionEntry } from "@/lib/api/types";
import { amount, date, int, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import { useHashRoute } from "@/lib/use-hash-route";
import { ProductionDocument } from "./production-document";
import { ProductionEditor } from "./production-editor";

/** One production entry with its lines. */
export function useProductionEntry(id: string | undefined) {
  return useQuery<ProductionEntry>(
    id ? `${PATHS.productionEntries}:${id}` : null,
    async () => (await api.get<{ data: ProductionEntry }>(`${PATHS.productionEntries}/${id}`)).data,
  );
}

export function ProductionView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  const { can } = useSession();

  if (view === "new" && can("production.create")) return <ProductionEditor key="new" entry={null} onExit={() => go("")} onSaved={(e) => go(`view/${e.id}`)} />;
  if ((view === "view" || view === "edit") && id) return <ProductionDetail key={id} id={id} edit={view === "edit"} go={go} />;
  return <ProductionList go={go} />;
}

function ProductionDetail({ id, edit, go }: { id: string; edit: boolean; go: (h: string) => void }) {
  const { can } = useSession();
  const entry = useProductionEntry(id);
  return (
    <QueryGate query={entry}>
      {entry.data &&
        (edit && entry.data.status === "draft" && can("production.create") ? (
          <ProductionEditor entry={entry.data} onExit={() => go(`view/${id}`)} onSaved={(e) => go(`view/${e.id}`)} />
        ) : (
          <ProductionDocument entry={entry.data} onBack={() => go("")} onEdit={() => go(`edit/${id}`)} />
        ))}
    </QueryGate>
  );
}

function ProductionList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const warehouses = useWarehouses();
  const today = useToday();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = {
    status: status || undefined,
    warehouse_id: warehouse || undefined,
    date_from: from || undefined,
    date_to: to || undefined,
  };
  const entries = useQuery<ProductionEntry[]>(`${PATHS.productionEntries}:list:${JSON.stringify(filters)}`, () =>
    fetchAll<ProductionEntry>(PATHS.productionEntries, filters, 100, 10),
  );

  const monthStart = today ? `${today.slice(0, 8)}01` : null;
  const stats = useQuery(monthStart ? `${PATHS.productionEntries}:stats:${monthStart}` : null, async () => {
    const [drafts, month] = await Promise.all([
      api.get<{ meta: { total: number } }>(PATHS.productionEntries, { status: "draft", per_page: 1 }),
      fetchAll<ProductionEntry>(PATHS.productionEntries, { status: "posted", date_from: monthStart }, 100, 10),
    ]);
    return { drafts: drafts.meta.total, postedCount: month.length, postedValue: month.reduce((a, e) => a + num(e.total_cost), 0) };
  });

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (entries.data ?? []).filter((e) => !t || [e.entry_number, e.batch_reference ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [entries.data, q]);

  const filtersOn = !!(q || status || warehouse || from || to);
  const drafts = stats.data?.drafts ?? 0;

  const columns: Column<ProductionEntry>[] = [
    { key: "number", header: "Entry no.", sortValue: (e) => e.entry_number, cell: (e) => <span className="font-mono text-[12px] font-medium text-accent">{e.entry_number}</span> },
    { key: "date", header: "Date", sortValue: (e) => e.production_date + (e.created_at ?? ""), cell: (e) => <span className="tnum">{date(e.production_date)}</span> },
    {
      key: "batch",
      header: "Batch",
      sortValue: (e) => e.batch_reference ?? "",
      cell: (e) => (e.batch_reference ? <span className="font-mono text-[12px]">{e.batch_reference}</span> : <span className="text-fg-subtle">—</span>),
      hideBelow: "md",
    },
    { key: "warehouse", header: "Store", sortValue: (e) => e.warehouse?.name ?? "", cell: (e) => e.warehouse?.name, hideBelow: "md" },
    { key: "lines", header: "Lines", align: "right", sortValue: (e) => e.line_count ?? 0, cell: (e) => e.line_count ?? "—", hideBelow: "lg" },
    { key: "total", header: "Cost (LKR)", align: "right", sortValue: (e) => num(e.total_cost), cell: (e) => <span className="font-medium">{amount(num(e.total_cost))}</span> },
    { key: "status", header: "Status", sortValue: (e) => e.status, cell: (e) => <StatusBadge status={e.status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (e) => (
        <div className="flex justify-end gap-1">
          {e.status === "draft" && can("production.create") && (
            <Button
              size="sm"
              variant="ghost"
              icon={Pencil}
              aria-label={`Edit ${e.entry_number}`}
              onClick={(ev) => {
                ev.stopPropagation();
                go(`edit/${e.id}`);
              }}
            >
              <span className="hidden xl:inline">Edit</span>
            </Button>
          )}
          <Button
            size="sm"
            variant="ghost"
            icon={Eye}
            aria-label={`View ${e.entry_number}`}
            onClick={(ev) => {
              ev.stopPropagation();
              go(`view/${e.id}`);
            }}
          >
            <span className="hidden xl:inline">View</span>
          </Button>
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Production" }, { label: "Production Entries" }]}
        title="Production Entries"
        description="Record finished goods made and receive them into a store. Drafts do not affect stock until posted."
        actions={
          can("production.create") ? (
            <Button variant="primary" icon={Plus} onClick={() => go("new")}>
              New production entry
            </Button>
          ) : undefined
        }
      />

      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Draft entries" value={int(drafts)} icon={FileClock} tone={drafts ? "warning" : "success"} note={drafts ? "Awaiting posting" : "Nothing pending"} />
        <StatCard label="Posted this month" value={int(stats.data?.postedCount ?? 0)} icon={Send} tone="success" note="Production runs" />
        <StatCard label="Produced this month" value={moneyShort(stats.data?.postedValue ?? 0)} icon={Boxes} tone="info" note="At the cost entered" />
      </div>

      <Card>
        <Toolbar right={<span className="tnum">{rows.length} entries</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Entry no. or batch…" className="sm:w-64" label="Search production entries" />
          <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
            <option value="">Any status</option>
            <option value="draft">Draft</option>
            <option value="posted">Posted</option>
            <option value="cancelled">Cancelled</option>
          </Select>
          <Select aria-label="Filter by store" value={warehouse} onChange={(e) => setWarehouse(e.target.value)} className="sm:w-48">
            <option value="">All stores</option>
            {(warehouses.data ?? []).map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
          {filtersOn && (
            <Button
              variant="ghost"
              size="sm"
              onClick={() => {
                setQ("");
                setStatus("");
                setWarehouse("");
                setFrom("");
                setTo("");
              }}
            >
              Clear filters
            </Button>
          )}
        </Toolbar>
        <QueryGate query={entries}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(e) => e.id}
            onRowClick={(e) => go(`view/${e.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Production entries"
            empty={
              <EmptyState
                icon={Factory}
                title={filtersOn ? "No entries match these filters" : "No production entries yet"}
                description={filtersOn ? "Adjust or clear the filters." : "Create an entry when a batch of finished goods is made."}
                action={
                  !filtersOn && can("production.create") ? (
                    <Button variant="primary" icon={Plus} onClick={() => go("new")}>
                      New production entry
                    </Button>
                  ) : undefined
                }
              />
            }
          />
        </QueryGate>
      </Card>
    </>
  );
}
