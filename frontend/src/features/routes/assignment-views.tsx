"use client";

import { CalendarDays, Car, Plus, Route as RouteIcon, TriangleAlert, Users } from "lucide-react";
import { useMemo, useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { Select } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS, useReps, useVehicles } from "@/lib/api/resources";
import type { RouteSchedule } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { date } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { RouteCustomersPanel } from "./route-customers";
import { DAYS, ScheduleFormDialog, dayLong, endSchedule, useAllRoutes } from "./route-shared";

/** Customer Route Assignment: pick a route, then manage its customers and visit order. */
export function CustomerRouteAssignmentView() {
  const routes = useAllRoutes();
  const [hash, go] = useHashRoute();
  const routeId = hash[0] ?? "";
  const route = (routes.data ?? []).find((r) => r.id === routeId);

  return (
    <>
      <PageHeader
        title="Customer Route Assignment"
        description="Assign customers to routes and set the visit order. Uses customer records, area and city — no customer GPS coordinates."
        crumbs={[{ label: "Sales & Distribution" }, { label: "Route Management", href: "/distribution/routes" }, { label: "Customer assignment" }]}
      />
      <QueryGate query={routes}>
        <Card className="mb-4">
          <div className="flex flex-wrap items-center gap-3 px-4 py-3">
            <RouteIcon className="size-4 text-fg-subtle" aria-hidden />
            <div className="w-full sm:w-96">
              <Select aria-label="Route" value={routeId} onChange={(e) => go(e.target.value)}>
                <option value="">Choose a route…</option>
                {(routes.data ?? []).map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.code} · {r.name}
                    {r.area ? ` (${r.area})` : ""} — {r.customer_count ?? 0} customers{r.status !== "active" ? " — inactive" : ""}
                  </option>
                ))}
              </Select>
            </div>
            {route?.schedules && route.schedules.length > 0 && (
              <div className="flex flex-wrap gap-1">
                {route.schedules.map((s) => (
                  <Badge key={s.id} tone="accent">
                    {dayLong(s.day_of_week)} · {s.sales_representative?.code}
                  </Badge>
                ))}
              </div>
            )}
          </div>
        </Card>
        {route ? (
          <RouteCustomersPanel route={route} />
        ) : (
          <Card>
            <EmptyState icon={Users} title="Choose a route" description="Select a route above to see its customers, add unassigned customers and change the visit order." />
          </Card>
        )}
      </QueryGate>
    </>
  );
}

/**
 * Representative & Vehicle Assignment: a weekly board (representatives × weekdays) of the
 * schedules in force today, with add/end and server-checked conflicts.
 */
export function RouteScheduleBoardView() {
  const { can } = useSession();
  const toast = useToast();
  const reps = useReps();
  const vehicles = useVehicles();
  const [vehicle, setVehicle] = useState("");
  const [adding, setAdding] = useState<{ day?: number; rep?: string } | null>(null);
  const [ending, setEnding] = useState<RouteSchedule | null>(null);

  const board = useQuery<RouteSchedule[]>(`${PATHS.routeSchedules}:board:${vehicle}`, async () =>
    (await api.get<{ data: RouteSchedule[] }>(PATHS.routeSchedules, { vehicle_id: vehicle || undefined })).data,
  );

  const activeReps = useMemo(() => (reps.data ?? []).filter((r) => r.status === "active"), [reps.data]);
  const cell = (repId: string, day: number) => (board.data ?? []).filter((s) => s.sales_representative?.id === repId && s.day_of_week === day);

  // Vehicles used by more than one representative on the same weekday cannot be saved, but older
  // data may predate the rule; flag it.
  const vehicleClashes = useMemo(() => {
    const seen = new Map<string, Set<string>>();
    for (const s of board.data ?? []) {
      if (!s.vehicle) continue;
      const k = `${s.vehicle.id}:${s.day_of_week}`;
      seen.set(k, new Set([...(seen.get(k) ?? []), s.sales_representative?.id ?? ""]));
    }
    return [...seen.values()].filter((set) => set.size > 1).length;
  }, [board.data]);

  const unscheduledReps = activeReps.filter((r) => !(board.data ?? []).some((s) => s.sales_representative?.id === r.id));

  const doEnd = async () => {
    if (!ending) return;
    try {
      await endSchedule(ending.id);
      toast.success("Schedule ended");
    } catch (err) {
      toast.error("Could not end the schedule", errorMessage(err));
    } finally {
      setEnding(null);
    }
  };

  return (
    <>
      <PageHeader
        title="Representative & Vehicle Assignment"
        description="Who works which route, with which vehicle, on each weekday (schedules in force today)."
        crumbs={[{ label: "Sales & Distribution" }, { label: "Route Management", href: "/distribution/routes" }, { label: "Weekly plan" }]}
        actions={
          can("distribution.routes.manage") && (
            <Button variant="primary" icon={Plus} onClick={() => setAdding({})}>
              Add schedule
            </Button>
          )
        }
      />
      {vehicleClashes > 0 && (
        <Notice tone="warning" icon={TriangleAlert} title="Vehicle conflicts" className="mb-4">
          {vehicleClashes} vehicle/day combination(s) are planned for more than one representative.
        </Notice>
      )}
      <Card>
        <CardHeader
          title="Weekly plan"
          description={unscheduledReps.length ? `${unscheduledReps.length} active representative(s) have no route planned.` : "Every active representative has at least one planned day."}
          actions={
            <div className="w-56">
              <Select aria-label="Vehicle" value={vehicle} onChange={(e) => setVehicle(e.target.value)}>
                <option value="">All vehicles</option>
                {(vehicles.data ?? []).map((v) => (
                  <option key={v.id} value={v.id}>
                    {v.code} · {v.registration_number}
                  </option>
                ))}
              </Select>
            </div>
          }
        />
        <QueryGate query={board}>
          {activeReps.length === 0 ? (
            <EmptyState icon={Users} title="No active sales representatives" />
          ) : (
            <div className="overflow-x-auto scrollbar-thin">
              <table className="w-full min-w-[900px] border-collapse text-[13px]">
                <thead>
                  <tr className="bg-surface-2 text-left text-[12px] text-fg-muted">
                    <th className="sticky left-0 z-10 w-48 bg-surface-2 px-3 py-2 font-medium">Representative</th>
                    {DAYS.map((d) => (
                      <th key={d.value} className="px-2 py-2 font-medium">
                        {d.short}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {activeReps
                    .filter((r) => !vehicle || (board.data ?? []).some((s) => s.sales_representative?.id === r.id))
                    .map((r) => (
                      <tr key={r.id} className="border-t border-border align-top">
                        <th scope="row" className="sticky left-0 z-10 bg-surface px-3 py-2 text-left font-medium text-fg">
                          <div>{r.name}</div>
                          <div className="font-mono text-[11px] text-fg-muted">{r.code}</div>
                        </th>
                        {DAYS.map((d) => {
                          const list = cell(r.id, d.value);
                          return (
                            <td key={d.value} className={cn("px-1.5 py-1.5", list.length > 1 && "bg-danger-soft")}>
                              {list.map((s) => (
                                <div key={s.id} className="mb-1 rounded-md border border-accent-line/50 bg-accent-soft/50 px-2 py-1">
                                  <div className="truncate font-medium text-fg" title={s.sales_route?.name ?? ""}>
                                    {s.sales_route?.code}
                                  </div>
                                  <div className="truncate text-[11px] text-fg-muted">
                                    {s.vehicle ? (
                                      <>
                                        <Car className="mr-0.5 inline size-3" aria-hidden />
                                        {s.vehicle.code}
                                      </>
                                    ) : (
                                      "No vehicle"
                                    )}
                                  </div>
                                  <div className="text-[10px] text-fg-subtle">until {s.effective_to ? date(s.effective_to) : "open"}</div>
                                  {can("distribution.routes.manage") && (
                                    <button type="button" className="text-[11px] text-danger hover:underline" onClick={() => setEnding(s)}>
                                      End
                                    </button>
                                  )}
                                </div>
                              ))}
                              {list.length === 0 && can("distribution.routes.manage") && (
                                <button
                                  type="button"
                                  onClick={() => setAdding({ day: d.value, rep: r.id })}
                                  className="grid h-12 w-full place-items-center rounded-md border border-dashed border-border text-fg-subtle hover:border-accent hover:text-accent"
                                  aria-label={`Plan ${r.name} on ${d.long}`}
                                >
                                  <Plus className="size-4" />
                                </button>
                              )}
                            </td>
                          );
                        })}
                      </tr>
                    ))}
                </tbody>
              </table>
            </div>
          )}
        </QueryGate>
      </Card>
      {(board.data ?? []).length === 0 && board.data !== undefined && (
        <p className="mt-3 text-[13px] text-fg-muted">
          <CalendarDays className="mr-1 inline size-4" aria-hidden />
          No schedules are in force today. Use “Add schedule” or the + buttons to plan visiting days.
        </p>
      )}
      {adding && <ScheduleFormDialog defaultDay={adding.day} defaultRepId={adding.rep} onClose={() => setAdding(null)} />}
      <ConfirmDialog
        open={!!ending}
        onCancel={() => setEnding(null)}
        onConfirm={() => void doEnd()}
        title="End this schedule?"
        message={ending ? `${ending.sales_representative?.code} on ${ending.sales_route?.code} (${dayLong(ending.day_of_week)}) ends today. It stays in the history.` : null}
        confirmLabel="End schedule"
        tone="danger"
      />
    </>
  );
}
