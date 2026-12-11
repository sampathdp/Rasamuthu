"use client";

import { ClipboardList, Eye, FileClock, Pencil, Plus, Send } from "lucide-react";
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
import { PATHS, useSuppliers, useWarehouses } from "@/lib/api/resources";
import type { GoodsReceivedNote } from "@/lib/api/types";
import { amount, date, int, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";
import { useHashRoute } from "@/lib/use-hash-route";
import { GrnDocument } from "./grn-document";
import { GrnEditor } from "./grn-editor";

/** One GRN with its lines. */
export function useGrn(id: string | undefined) {
  return useQuery<GoodsReceivedNote>(id ? `${PATHS.grns}:${id}` : null, async () => (await api.get<{ data: GoodsReceivedNote }>(`${PATHS.grns}/${id}`)).data);
}

export function GrnView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  const { can } = useSession();

  if (view === "new" && can("purchasing.create")) return <GrnEditor key="new" grn={null} onExit={() => go("")} onSaved={(g) => go(`view/${g.id}`)} />;
  if ((view === "view" || view === "edit") && id) return <GrnDetail key={id} id={id} edit={view === "edit"} go={go} />;
  return <GrnList go={go} />;
}

function GrnDetail({ id, edit, go }: { id: string; edit: boolean; go: (h: string) => void }) {
  const { can } = useSession();
  const grn = useGrn(id);
  return (
    <QueryGate query={grn}>
      {grn.data &&
        (edit && grn.data.status === "draft" && can("purchasing.create") ? (
          <GrnEditor grn={grn.data} onExit={() => go(`view/${id}`)} onSaved={(g) => go(`view/${g.id}`)} />
        ) : (
          <GrnDocument grn={grn.data} onBack={() => go("")} onEdit={() => go(`edit/${id}`)} />
        ))}
    </QueryGate>
  );
}

function GrnList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const suppliers = useSuppliers();
  const warehouses = useWarehouses();
  const today = useToday();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [supplier, setSupplier] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = {
    status: status || undefined,
    supplier_id: supplier || undefined,
    warehouse_id: warehouse || undefined,
    date_from: from || undefined,
    date_to: to || undefined,
  };
  const grns = useQuery<GoodsReceivedNote[]>(`${PATHS.grns}:list:${JSON.stringify(filters)}`, () => fetchAll<GoodsReceivedNote>(PATHS.grns, filters, 100, 10));

  const monthStart = today ? `${today.slice(0, 8)}01` : null;
  const stats = useQuery(monthStart ? `${PATHS.grns}:stats:${monthStart}` : null, async () => {
    const [drafts, month] = await Promise.all([
      api.get<{ meta: { total: number } }>(PATHS.grns, { status: "draft", per_page: 1 }),
      fetchAll<GoodsReceivedNote>(PATHS.grns, { status: "posted", date_from: monthStart }, 100, 10),
    ]);
    return { drafts: drafts.meta.total, postedCount: month.length, postedValue: month.reduce((a, g) => a + num(g.total_cost), 0) };
  });

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (grns.data ?? []).filter(
      (g) => !t || [g.grn_number, g.supplier_delivery_reference ?? "", g.supplier?.name ?? ""].some((f) => f.toLowerCase().includes(t)),
    );
  }, [grns.data, q]);

  const filtersOn = !!(q || status || supplier || warehouse || from || to);
  const drafts = stats.data?.drafts ?? 0;

  const columns: Column<GoodsReceivedNote>[] = [
    { key: "number", header: "GRN no.", sortValue: (g) => g.grn_number, cell: (g) => <span className="font-mono text-[12px] font-medium text-accent">{g.grn_number}</span> },
    { key: "date", header: "Date", sortValue: (g) => g.received_date + (g.created_at ?? ""), cell: (g) => <span className="tnum">{date(g.received_date)}</span> },
    {
      key: "supplier",
      header: "Supplier",
      sortValue: (g) => g.supplier?.name ?? "",
      cell: (g) => (
        <div className="min-w-[170px]">
          <div className="font-medium">{g.supplier?.name}</div>
          {g.supplier_delivery_reference && <div className="font-mono text-[11px] text-fg-subtle">Ref {g.supplier_delivery_reference}</div>}
        </div>
      ),
    },
    { key: "warehouse", header: "Warehouse", sortValue: (g) => g.warehouse?.name ?? "", cell: (g) => g.warehouse?.name, hideBelow: "md" },
    { key: "lines", header: "Lines", align: "right", sortValue: (g) => g.line_count ?? 0, cell: (g) => g.line_count ?? "—", hideBelow: "lg" },
    { key: "total", header: "Cost (LKR)", align: "right", sortValue: (g) => num(g.total_cost), cell: (g) => <span className="font-medium">{amount(num(g.total_cost))}</span> },
    { key: "status", header: "Status", sortValue: (g) => g.status, cell: (g) => <StatusBadge status={g.status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (g) => (
        <div className="flex justify-end gap-1">
          {g.status === "draft" && can("purchasing.create") && (
            <Button
              size="sm"
              variant="ghost"
              icon={Pencil}
              aria-label={`Edit ${g.grn_number}`}
              onClick={(e) => {
                e.stopPropagation();
                go(`edit/${g.id}`);
              }}
            >
              <span className="hidden xl:inline">Edit</span>
            </Button>
          )}
          <Button
            size="sm"
            variant="ghost"
            icon={Eye}
            aria-label={`View ${g.grn_number}`}
            onClick={(e) => {
              e.stopPropagation();
              go(`view/${g.id}`);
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
        crumbs={[{ label: "Purchasing" }, { label: "Goods Received Notes" }]}
        title="Goods Received Notes"
        description="Receive supplier deliveries into a warehouse. Drafts do not affect stock until posted."
        actions={
          can("purchasing.create") ? (
            <Button variant="primary" icon={Plus} onClick={() => go("new")}>
              New GRN
            </Button>
          ) : undefined
        }
      />

      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Draft GRNs" value={int(drafts)} icon={FileClock} tone={drafts ? "warning" : "success"} note={drafts ? "Awaiting posting" : "Nothing pending"} />
        <StatCard label="Posted this month" value={int(stats.data?.postedCount ?? 0)} icon={Send} tone="success" note="Goods received" />
        <StatCard label="Received this month" value={moneyShort(stats.data?.postedValue ?? 0)} icon={ClipboardList} tone="info" note="At cost, excluding tax" />
      </div>

      <Card>
        <Toolbar right={<span className="tnum">{rows.length} GRNs</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="GRN no., supplier, reference…" className="sm:w-64" label="Search GRNs" />
          <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
            <option value="">Any status</option>
            <option value="draft">Draft</option>
            <option value="posted">Posted</option>
            <option value="cancelled">Cancelled</option>
          </Select>
          <Select aria-label="Filter by supplier" value={supplier} onChange={(e) => setSupplier(e.target.value)} className="sm:w-48">
            <option value="">All suppliers</option>
            {(suppliers.data ?? []).map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </Select>
          <Select aria-label="Filter by warehouse" value={warehouse} onChange={(e) => setWarehouse(e.target.value)} className="sm:w-48">
            <option value="">All warehouses</option>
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
                setSupplier("");
                setWarehouse("");
                setFrom("");
                setTo("");
              }}
            >
              Clear filters
            </Button>
          )}
        </Toolbar>
        <QueryGate query={grns}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(g) => g.id}
            onRowClick={(g) => go(`view/${g.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Goods received notes"
            empty={
              <EmptyState
                icon={ClipboardList}
                title={filtersOn ? "No GRNs match these filters" : "No GRNs yet"}
                description={filtersOn ? "Adjust or clear the filters." : "Create a GRN when goods arrive from a supplier."}
                action={
                  !filtersOn && can("purchasing.create") ? (
                    <Button variant="primary" icon={Plus} onClick={() => go("new")}>
                      New GRN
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
