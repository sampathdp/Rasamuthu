"use client";

import { ArrowLeft, CalendarDays, Car, History, Map, Pencil, Plus, Power, Route as RouteIcon, UserCheck, Users } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button, ButtonLink } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { SearchInput, Select } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { RouteCustomer, RouteSchedule, SalesRoute } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { date, dateTime, int } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { RouteCustomersPanel } from "./route-customers";
import { DAYS, RouteFormDialog, ScheduleFormDialog, dayLong, dayShort, endSchedule, invalidateRoutes, useAllRoutes } from "./route-shared";

/** Route Management: list (#) and route details (#<route id>/<tab>). */
export function RoutesView() {
  const [hash, go] = useHashRoute();
  const routes = useAllRoutes();
  const [editing, setEditing] = useState<SalesRoute | "new" | null>(null);

  const id = hash[0];
  const selected = id ? (routes.data ?? []).find((r) => r.id === id) : undefined;

  return (
    <>
      {id ? (
        <QueryGate query={routes}>
          {selected ? (
            <RouteDetail route={selected} tab={hash[1] ?? "schedule"} go={go} onEdit={() => setEditing(selected)} />
          ) : (
            <EmptyState icon={RouteIcon} title="Route not found" action={<Button onClick={() => go("")}>Back to routes</Button>} />
          )}
        </QueryGate>
      ) : (
        <RouteList routes={routes} onOpen={(r) => go(r.id)} onNew={() => setEditing("new")} onEdit={setEditing} />
      )}
      {editing && (
        <RouteFormDialog route={editing === "new" ? null : editing} onClose={() => setEditing(null)} onSaved={(r) => editing === "new" && go(r.id)} />
      )}
    </>
  );
}

function scheduleSummary(r: SalesRoute) {
  const list = r.schedules ?? [];
  if (list.length === 0) return <span className="text-fg-subtle">Not scheduled</span>;
  return (
    <div className="flex flex-wrap gap-1">
      {list.map((s) => (
        <Badge key={s.id} tone="accent">
          {dayShort(s.day_of_week)} · {s.sales_representative?.code}
          {s.vehicle ? ` · ${s.vehicle.code}` : ""}
        </Badge>
      ))}
    </div>
  );
}

function RouteList({
  routes,
  onOpen,
  onNew,
  onEdit,
}: {
  routes: ReturnType<typeof useAllRoutes>;
  onOpen: (r: SalesRoute) => void;
  onNew: () => void;
  onEdit: (r: SalesRoute) => void;
}) {
  const { can } = useSession();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [day, setDay] = useState("");
  const unassigned = useQuery<number>(`${PATHS.routeCustomers}:unassigned-count`, async () => {
    const res = await api.get<{ meta: { total: number } }>(PATHS.routeCustomers, { assignment: "unassigned", per_page: 1 });
    return res.meta.total;
  });

  const all = useMemo(() => routes.data ?? [], [routes.data]);
  const rows = useMemo(() => {
    const term = q.trim().toLowerCase();
    return all.filter(
      (r) =>
        (!term || [r.code, r.name, r.area, ...(r.schedules ?? []).map((s) => `${s.sales_representative?.code} ${s.sales_representative?.name}`)].some((f) => (f ?? "").toLowerCase().includes(term))) &&
        (!status || r.status === status) &&
        (!day || (r.schedules ?? []).some((s) => s.day_of_week === Number(day))),
    );
  }, [all, q, status, day]);

  const columns: Column<SalesRoute>[] = [
    { key: "code", header: "Code", sortValue: (r) => r.code, cell: (r) => <span className="font-mono text-[12px] text-fg-muted">{r.code}</span>, width: "110px" },
    {
      key: "name",
      header: "Route",
      sortValue: (r) => r.name,
      cell: (r) => (
        <div className="min-w-[160px]">
          <div className="font-medium text-fg">{r.name}</div>
          <div className="text-[12px] text-fg-muted">{r.area || r.branch?.name || " "}</div>
        </div>
      ),
    },
    { key: "schedule", header: "Visiting days (rep · vehicle)", cell: scheduleSummary, hideBelow: "md" },
    { key: "customers", header: "Customers", align: "right", sortValue: (r) => r.customer_count ?? 0, cell: (r) => int(r.customer_count ?? 0) },
    { key: "status", header: "Status", sortValue: (r) => r.status, cell: (r) => <StatusBadge status={r.status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (r) =>
        can("distribution.routes.manage") ? (
          <Button
            size="sm"
            variant="ghost"
            icon={Pencil}
            onClick={(e) => {
              e.stopPropagation();
              onEdit(r);
            }}
          >
            Edit
          </Button>
        ) : null,
    },
  ];

  const active = all.filter((r) => r.status === "active").length;
  const assignedCustomers = all.reduce((sum, r) => sum + (r.customer_count ?? 0), 0);
  const unscheduled = all.filter((r) => r.status === "active" && (r.schedules ?? []).length === 0).length;

  return (
    <>
      <PageHeader
        title="Route Management"
        description="Sales routes, visiting days, representatives, vehicles and customer visit order."
        crumbs={[{ label: "Sales & Distribution" }, { label: "Route Management" }]}
        actions={
          <>
            <ButtonLink href="/distribution/route-customers" variant="secondary" icon={Users}>
              Customer assignment
            </ButtonLink>
            {can("distribution.routes.manage") && (
              <Button variant="primary" icon={Plus} onClick={onNew}>
                New route
              </Button>
            )}
          </>
        }
      />
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Active routes" value={int(active)} icon={RouteIcon} note={`${int(all.length - active)} inactive`} />
        <StatCard label="Customers on routes" value={int(assignedCustomers)} icon={Users} tone="success" />
        <StatCard
          label="Unassigned customers"
          value={unassigned.data === undefined ? "…" : int(unassigned.data)}
          icon={Users}
          tone={unassigned.data ? "warning" : "success"}
          note={<Link href="/distribution/route-customers" className="text-accent hover:underline">Assign them</Link>}
        />
        <StatCard label="Active routes without schedule" value={int(unscheduled)} icon={CalendarDays} tone={unscheduled ? "warning" : "info"} />
      </div>
      <Card>
        <Toolbar
          right={
            <>
              <Select aria-label="Visiting day" value={day} onChange={(e) => setDay(e.target.value)}>
                <option value="">Any day</option>
                {DAYS.map((d) => (
                  <option key={d.value} value={d.value}>
                    {d.long}
                  </option>
                ))}
              </Select>
              <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}>
                <option value="">All statuses</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
              </Select>
            </>
          }
        >
          <SearchInput value={q} onChange={setQ} placeholder="Code, name, area or representative" className="w-full sm:w-72" />
        </Toolbar>
        <QueryGate query={routes}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.id}
            onRowClick={onOpen}
            pageSize={25}
            empty={<EmptyState icon={RouteIcon} title={all.length ? "No routes match the filters" : "No routes yet"} description={all.length ? undefined : "Create the first route to start planning visits."} />}
          />
        </QueryGate>
      </Card>
    </>
  );
}

const TABS = [
  { key: "schedule", label: "Visiting days", icon: CalendarDays },
  { key: "customers", label: "Customers", icon: Users },
  { key: "history", label: "History", icon: History },
] as const;

function RouteDetail({ route, tab, go, onEdit }: { route: SalesRoute; tab: string; go: (h: string) => void; onEdit: () => void }) {
  const { can } = useSession();
  const toast = useToast();
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const active = route.status === "active";

  const toggle = async () => {
    setBusy(true);
    try {
      await api.post(`${PATHS.routes}/${route.id}/${active ? "deactivate" : "activate"}`);
      invalidateRoutes();
      toast.success(active ? "Route deactivated" : "Route activated");
    } catch (err) {
      toast.error(active ? "Could not deactivate the route" : "Could not activate the route", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirm(false);
    }
  };

  return (
    <>
      <PageHeader
        title={
          <span className="flex items-center gap-2">
            {route.name} <StatusBadge status={route.status} />
          </span>
        }
        description={[route.code, route.area, route.branch?.name].filter(Boolean).join(" · ")}
        crumbs={[{ label: "Sales & Distribution" }, { label: "Route Management", href: "/distribution/routes" }, { label: route.code }]}
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={() => go("")}>
              All routes
            </Button>
            {can("gps.view") && (
              <ButtonLink href={`/gps/history#route=${route.id}`} variant="secondary" icon={Map}>
                GPS history
              </ButtonLink>
            )}
            {can("distribution.routes.manage") && (
              <>
                <Button icon={Pencil} onClick={onEdit}>
                  Edit
                </Button>
                <Button icon={Power} variant={active ? "secondary" : "success"} onClick={() => setConfirm(true)}>
                  {active ? "Deactivate" : "Activate"}
                </Button>
              </>
            )}
          </>
        }
      />
      <div className="mb-4 grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <Card>
          <CardBody>
            <DetailList
              items={[
                ["Route code", route.code],
                ["Area / territory", route.area || "—"],
                ["Branch", route.branch?.name ?? "—"],
                ["Customers", int(route.customer_count ?? 0)],
                ["Description", route.description || "—"],
              ]}
            />
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="This week" description="Planned representative and vehicle" />
          <ul className="divide-y divide-border text-[13px]">
            {DAYS.map((d) => {
              const s = (route.schedules ?? []).find((x) => x.day_of_week === d.value);
              return (
                <li key={d.value} className="flex items-center justify-between gap-2 px-4 py-1.5">
                  <span className="w-10 text-fg-muted">{d.short}</span>
                  <span className={cn("flex-1 truncate", s ? "text-fg" : "text-fg-subtle")}>
                    {s ? `${s.sales_representative?.code} · ${s.sales_representative?.name}` : "—"}
                  </span>
                  {s?.vehicle && <Badge>{s.vehicle.code}</Badge>}
                </li>
              );
            })}
          </ul>
        </Card>
      </div>

      <div role="tablist" className="mb-4 flex gap-1 border-b border-border">
        {TABS.map((t) => (
          <button
            key={t.key}
            role="tab"
            aria-selected={tab === t.key}
            onClick={() => go(`${route.id}/${t.key}`)}
            className={cn(
              "-mb-px flex items-center gap-1.5 border-b-2 px-3 py-2 text-[13px] font-medium",
              tab === t.key ? "border-accent text-accent" : "border-transparent text-fg-muted hover:text-fg",
            )}
          >
            <t.icon className="size-4" aria-hidden /> {t.label}
          </button>
        ))}
      </div>

      {tab === "customers" ? <RouteCustomersPanel route={route} /> : tab === "history" ? <RouteHistory route={route} /> : <RouteSchedules route={route} />}

      <ConfirmDialog
        open={confirm}
        onCancel={() => setConfirm(false)}
        onConfirm={() => void toggle()}
        title={active ? "Deactivate route?" : "Activate route?"}
        message={
          active
            ? "An inactive route cannot receive new customers or schedules. Deactivation is refused while a visiting-day schedule is still in force — end those first."
            : "The route can receive customers and schedules again."
        }
        confirmLabel={busy ? "Working…" : active ? "Deactivate" : "Activate"}
        tone={active ? "danger" : "primary"}
      />
    </>
  );
}

function RouteSchedules({ route }: { route: SalesRoute }) {
  const { can } = useSession();
  const toast = useToast();
  const [includeEnded, setIncludeEnded] = useState(false);
  const [adding, setAdding] = useState(false);
  const [ending, setEnding] = useState<RouteSchedule | null>(null);
  const schedules = useQuery<RouteSchedule[]>(`${PATHS.routeSchedules}:route:${route.id}:${includeEnded}`, async () =>
    (await api.get<{ data: RouteSchedule[] }>(`${PATHS.routes}/${route.id}/schedules`, { include_ended: includeEnded })).data,
  );

  const doEnd = async () => {
    if (!ending) return;
    try {
      await endSchedule(ending.id);
      toast.success("Schedule ended", "It stays in the route history.");
    } catch (err) {
      toast.error("Could not end the schedule", errorMessage(err));
    } finally {
      setEnding(null);
    }
  };

  const columns: Column<RouteSchedule>[] = [
    { key: "day", header: "Day", sortValue: (s) => s.day_of_week, cell: (s) => <span className="font-medium">{dayLong(s.day_of_week)}</span> },
    {
      key: "rep",
      header: "Representative",
      cell: (s) => (
        <span>
          <UserCheck className="mr-1 inline size-3.5 text-fg-subtle" aria-hidden />
          {s.sales_representative?.code} · {s.sales_representative?.name}
        </span>
      ),
    },
    {
      key: "vehicle",
      header: "Vehicle",
      cell: (s) =>
        s.vehicle ? (
          <span>
            <Car className="mr-1 inline size-3.5 text-fg-subtle" aria-hidden />
            {s.vehicle.code} · {s.vehicle.name}
          </span>
        ) : (
          <span className="text-fg-subtle">—</span>
        ),
    },
    { key: "period", header: "Effective", cell: (s) => `${date(s.effective_from)} → ${s.effective_to ? date(s.effective_to) : "open"}` },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (s) =>
        can("distribution.routes.manage") && !s.ended_at ? (
          <Button size="sm" variant="ghost" onClick={() => setEnding(s)}>
            End
          </Button>
        ) : s.ended_at ? (
          <Badge>Ended</Badge>
        ) : null,
    },
  ];

  return (
    <Card>
      <CardHeader
        title="Visiting days"
        description="Different representatives can work this route on different days. A representative works one route per day."
        actions={
          <>
            <label className="flex items-center gap-1.5 text-[13px] text-fg-muted">
              <input type="checkbox" checked={includeEnded} onChange={(e) => setIncludeEnded(e.target.checked)} /> Show ended
            </label>
            {can("distribution.routes.manage") && (
              <Button size="sm" variant="primary" icon={Plus} disabled={route.status !== "active"} onClick={() => setAdding(true)}>
                Add schedule
              </Button>
            )}
          </>
        }
      />
      <QueryGate query={schedules}>
        <DataTable
          rows={schedules.data ?? []}
          columns={columns}
          rowKey={(s) => s.id}
          pageSize={25}
          empty={<EmptyState icon={CalendarDays} title="No visiting days planned" description="Add a schedule to plan a representative (and vehicle) on this route." />}
        />
      </QueryGate>
      {adding && <ScheduleFormDialog routeId={route.id} onClose={() => setAdding(false)} />}
      <ConfirmDialog
        open={!!ending}
        onCancel={() => setEnding(null)}
        onConfirm={() => void doEnd()}
        title="End this schedule?"
        message={ending ? `${ending.sales_representative?.code} will no longer be planned on ${route.code} on ${dayLong(ending.day_of_week)} from today. The schedule is kept as history.` : null}
        confirmLabel="End schedule"
        tone="danger"
      />
    </Card>
  );
}

function RouteHistory({ route }: { route: SalesRoute }) {
  const history = useQuery<RouteCustomer[]>(`${PATHS.routeCustomers}:history:${route.id}`, async () =>
    (await api.get<{ data: RouteCustomer[] }>(`${PATHS.routes}/${route.id}/customer-history`, { per_page: 100 })).data,
  );

  const columns: Column<RouteCustomer>[] = [
    {
      key: "customer",
      header: "Customer",
      cell: (h) => (
        <span>
          <span className="mr-2 font-mono text-[12px] text-fg-muted">{h.customer.code}</span>
          {h.customer.name}
        </span>
      ),
    },
    {
      key: "change",
      header: "Change",
      cell: (h) => {
        const here = h.sales_route?.id === route.id;
        if (here) return h.previous_sales_route ? <span>Moved in from {h.previous_sales_route.code}</span> : <span>Assigned</span>;
        return <span>Moved to {h.sales_route?.code}</span>;
      },
    },
    { key: "from", header: "From", sortValue: (h) => h.assigned_from, cell: (h) => dateTime(h.assigned_from) },
    { key: "to", header: "Until", cell: (h) => (h.assigned_to ? dateTime(h.assigned_to) : <Badge tone="success">Current</Badge>) },
    { key: "by", header: "By", cell: (h) => h.assigned_by ?? "—", hideBelow: "md" },
    { key: "reason", header: "End reason", cell: (h) => h.end_reason ?? "—", hideBelow: "lg" },
  ];

  return (
    <Card>
      <CardHeader title="Customer assignment history" description="Customers added to, moved from or removed from this route. History is never deleted." />
      <QueryGate query={history}>
        <DataTable rows={history.data ?? []} columns={columns} rowKey={(h) => `${h.customer.id}-${h.assigned_from}`} pageSize={25} empty={<EmptyState icon={History} title="No history yet" />} />
      </QueryGate>
    </Card>
  );
}
