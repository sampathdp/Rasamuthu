"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { DateInput, Field, FormSection, Input, Select, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, useBranches, useReps, useVehicles } from "@/lib/api/resources";
import type { RouteSchedule, SalesRoute } from "@/lib/api/types";

export const DAYS: { value: number; short: string; long: string }[] = [
  { value: 1, short: "Mon", long: "Monday" },
  { value: 2, short: "Tue", long: "Tuesday" },
  { value: 3, short: "Wed", long: "Wednesday" },
  { value: 4, short: "Thu", long: "Thursday" },
  { value: 5, short: "Fri", long: "Friday" },
  { value: 6, short: "Sat", long: "Saturday" },
  { value: 7, short: "Sun", long: "Sunday" },
];

export const dayShort = (d: number) => DAYS.find((x) => x.value === d)?.short ?? String(d);
export const dayLong = (d: number) => DAYS.find((x) => x.value === d)?.long ?? String(d);

/** Every route (active and inactive), for selectors. */
export function useAllRoutes() {
  return useQuery<SalesRoute[]>(`${PATHS.routes}:all`, () => fetchAll<SalesRoute>(PATHS.routes, { sort: "code" }));
}

/** Refreshes everything that shows routes, schedules or route customers. */
export function invalidateRoutes() {
  invalidate(PATHS.routes, PATHS.routeSchedules, PATHS.routeCustomers, PATHS.customers);
}

export function RouteFormDialog({ route, onClose, onSaved }: { route: SalesRoute | null; onClose: () => void; onSaved?: (r: SalesRoute) => void }) {
  const branches = useBranches();
  const toast = useToast();
  const [v, setV] = useState({
    code: route?.code ?? "",
    name: route?.name ?? "",
    area: route?.area ?? "",
    branch_id: route?.branch?.id ?? "",
    description: route?.description ?? "",
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof v, val: string) => setV((p) => ({ ...p, [k]: val }));

  const save = async () => {
    const e: Record<string, string> = {};
    if (!v.code.trim()) e.code = "Enter a route code.";
    if (!v.name.trim()) e.name = "Enter a route name.";
    if (!v.branch_id) e.branch_id = "Choose a branch.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    const body = { code: v.code.trim(), name: v.name.trim(), area: v.area.trim() || null, branch_id: v.branch_id, description: v.description.trim() || null };
    try {
      const res = route
        ? await api.patch<{ data: SalesRoute }>(`${PATHS.routes}/${route.id}`, body)
        : await api.post<{ data: SalesRoute }>(PATHS.routes, body);
      invalidateRoutes();
      toast.success(route ? "Route updated" : "Route created", `${res.data.code} · ${res.data.name}`);
      onSaved?.(res.data);
      onClose();
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Could not save the route", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title={route ? `Edit route ${route.code}` : "New route"}
      description="Routes group customers by area. Representatives and vehicles are planned per weekday on the route's Schedule tab."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {route ? "Save changes" : "Create route"}
          </Button>
        </>
      }
    >
      <FormSection title="Route" columns={2}>
        <Field label="Route code" required error={errors.code}>
          {(p) => <Input {...p} value={v.code} maxLength={20} placeholder="e.g. PND-01" onChange={(e) => set("code", e.target.value)} />}
        </Field>
        <Field label="Route name" required error={errors.name}>
          {(p) => <Input {...p} value={v.name} maxLength={150} placeholder="e.g. Panadura Town" onChange={(e) => set("name", e.target.value)} />}
        </Field>
        <Field label="Area / territory" error={errors.area}>
          {(p) => <Input {...p} value={v.area} maxLength={150} placeholder="e.g. Panadura" onChange={(e) => set("area", e.target.value)} />}
        </Field>
        <Field label="Branch" required error={errors.branch_id}>
          {(p) => (
            <Select {...p} value={v.branch_id} onChange={(e) => set("branch_id", e.target.value)}>
              <option value="">Choose…</option>
              {(branches.data ?? []).map((b) => (
                <option key={b.id} value={b.id}>
                  {b.code} · {b.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Description" span={2} error={errors.description}>
          {(p) => <Textarea {...p} value={v.description} maxLength={500} onChange={(e) => set("description", e.target.value)} />}
        </Field>
      </FormSection>
    </Dialog>
  );
}

/**
 * Plans a representative (and optionally a vehicle) on a route for one weekday. The server
 * rejects overlapping plans (route, representative or vehicle already planned that weekday)
 * with a clear message, shown here.
 */
export function ScheduleFormDialog({
  routeId,
  defaultDay,
  defaultRepId,
  onClose,
}: {
  routeId?: string;
  defaultDay?: number;
  defaultRepId?: string;
  onClose: () => void;
}) {
  const routes = useAllRoutes();
  const reps = useReps();
  const vehicles = useVehicles();
  const toast = useToast();
  const [v, setV] = useState({
    route: routeId ?? "",
    day: defaultDay ? String(defaultDay) : "",
    rep: defaultRepId ?? "",
    vehicle: "",
    from: "",
    to: "",
    notes: "",
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [conflict, setConflict] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof v, val: string) => setV((p) => ({ ...p, [k]: val }));

  const save = async () => {
    const e: Record<string, string> = {};
    if (!v.route) e.route = "Choose a route.";
    if (!v.day) e.day_of_week = "Choose a weekday.";
    if (!v.rep) e.sales_representative_id = "Choose a representative.";
    if (v.from && v.to && v.to < v.from) e.effective_to = "Must be on or after the start date.";
    setErrors(e);
    setConflict(null);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      await api.post<{ data: RouteSchedule }>(`${PATHS.routes}/${v.route}/schedules`, {
        day_of_week: Number(v.day),
        sales_representative_id: v.rep,
        vehicle_id: v.vehicle || null,
        effective_from: v.from || null,
        effective_to: v.to || null,
        notes: v.notes.trim() || null,
      });
      invalidateRoutes();
      toast.success("Schedule added");
      onClose();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409) setConflict(err.message);
      else if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Could not add the schedule", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const activeRoutes = (routes.data ?? []).filter((r) => r.status === "active");

  return (
    <Dialog
      open
      onClose={onClose}
      title="Plan representative and vehicle"
      description="One representative per route per weekday; a representative works one route per weekday; a vehicle serves one representative per weekday."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            Add schedule
          </Button>
        </>
      }
    >
      {conflict && (
        <Notice tone="danger" title="Conflicting assignment" className="mb-4">
          {conflict}
        </Notice>
      )}
      <FormSection title="Assignment" columns={2}>
        <Field label="Route" required error={errors.route}>
          {(p) => (
            <Select {...p} value={v.route} disabled={!!routeId} onChange={(e) => set("route", e.target.value)}>
              <option value="">Choose…</option>
              {activeRoutes.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.code} · {r.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Visiting day" required error={errors.day_of_week}>
          {(p) => (
            <Select {...p} value={v.day} onChange={(e) => set("day", e.target.value)}>
              <option value="">Choose…</option>
              {DAYS.map((d) => (
                <option key={d.value} value={d.value}>
                  {d.long}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Sales representative" required error={errors.sales_representative_id}>
          {(p) => (
            <Select {...p} value={v.rep} onChange={(e) => set("rep", e.target.value)}>
              <option value="">Choose…</option>
              {(reps.data ?? [])
                .filter((r) => r.status === "active")
                .map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.code} · {r.name}
                  </option>
                ))}
            </Select>
          )}
        </Field>
        <Field label="Vehicle" hint="Optional" error={errors.vehicle_id}>
          {(p) => (
            <Select {...p} value={v.vehicle} onChange={(e) => set("vehicle", e.target.value)}>
              <option value="">No vehicle</option>
              {(vehicles.data ?? [])
                .filter((x) => x.status === "active")
                .map((x) => (
                  <option key={x.id} value={x.id}>
                    {x.code} · {x.registration_number}
                  </option>
                ))}
            </Select>
          )}
        </Field>
        <Field label="Effective from" hint="Default: today" error={errors.effective_from}>
          {(p) => <DateInput {...p} value={v.from} onChange={(e) => set("from", e.target.value)} />}
        </Field>
        <Field label="Effective to" hint="Leave empty for open-ended" error={errors.effective_to}>
          {(p) => <DateInput {...p} value={v.to} onChange={(e) => set("to", e.target.value)} />}
        </Field>
        <Field label="Notes" span={2} error={errors.notes}>
          {(p) => <Input {...p} value={v.notes} maxLength={500} onChange={(e) => set("notes", e.target.value)} />}
        </Field>
      </FormSection>
    </Dialog>
  );
}

/** Ends a schedule (the row is kept as history). */
export async function endSchedule(scheduleId: string): Promise<void> {
  await api.post(`${PATHS.routeSchedules}/${scheduleId}/end`, {});
  invalidateRoutes();
}
