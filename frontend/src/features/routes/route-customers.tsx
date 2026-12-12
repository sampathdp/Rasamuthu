"use client";

import { ArrowDown, ArrowUp, ListOrdered, MapPinOff, Save, Trash2, UserPlus, Users, Undo2 } from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button, IconButton } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { SearchInput, Select } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { RouteCustomer, RouteCustomerSearchRow, SalesRoute } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { int } from "@/lib/format";
import { useSession } from "@/lib/session";
import { invalidateRoutes } from "./route-shared";

/**
 * Customers of one route (visit order, reorder, remove) next to a search over customers that
 * can be added (unassigned by default, or customers of other routes to move). Customer
 * information only — no coordinates or map pins.
 */
export function RouteCustomersPanel({ route }: { route: SalesRoute }) {
  const { can } = useSession();
  const canManage = can("distribution.routes.manage");
  const toast = useToast();

  const assigned = useQuery<RouteCustomer[]>(`${PATHS.routeCustomers}:route:${route.id}`, async () =>
    (await api.get<{ data: RouteCustomer[] }>(`${PATHS.routes}/${route.id}/customers`)).data,
  );

  // Local, unsaved visit order; dropped whenever fresh data arrives from the server.
  const [order, setOrder] = useState<RouteCustomer[] | null>(null);
  const [orderBase, setOrderBase] = useState(assigned.data);
  if (orderBase !== assigned.data) {
    setOrderBase(assigned.data);
    setOrder(null);
  }
  const rows = useMemo(() => order ?? assigned.data ?? [], [order, assigned.data]);
  const dirty = order !== null;
  const [removing, setRemoving] = useState<RouteCustomer | null>(null);
  const [busy, setBusy] = useState(false);
  const [groupByCity, setGroupByCity] = useState(false);

  const move = (index: number, delta: number) => {
    const next = [...rows];
    const target = index + delta;
    if (target < 0 || target >= next.length) return;
    [next[index], next[target]] = [next[target], next[index]];
    setOrder(next);
  };
  const setPosition = (index: number, position: number) => {
    if (!Number.isFinite(position)) return;
    const next = [...rows];
    const [row] = next.splice(index, 1);
    next.splice(Math.min(Math.max(position - 1, 0), next.length), 0, row);
    setOrder(next);
  };

  const saveOrder = async () => {
    setBusy(true);
    try {
      await api.put(`${PATHS.routes}/${route.id}/customers/sequence`, { customer_ids: rows.map((r) => r.customer.id) });
      invalidateRoutes();
      toast.success("Visit order saved");
    } catch (err) {
      toast.error("Could not save the visit order", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!removing) return;
    setBusy(true);
    try {
      await api.del(`${PATHS.routes}/${route.id}/customers/${removing.customer.id}`);
      invalidateRoutes();
      toast.success("Customer removed from route", `${removing.customer.name} is now unassigned.`);
    } catch (err) {
      toast.error("Could not remove the customer", errorMessage(err));
    } finally {
      setBusy(false);
      setRemoving(null);
    }
  };

  const grouped = useMemo(() => {
    const map = new Map<string, RouteCustomer[]>();
    for (const r of rows) {
      const k = r.customer.city || "No city recorded";
      map.set(k, [...(map.get(k) ?? []), r]);
    }
    return [...map.entries()].sort(([a], [b]) => a.localeCompare(b));
  }, [rows]);

  return (
    <div className="grid gap-4 xl:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
      <Card>
        <CardHeader
          title={`Customers on ${route.code}`}
          description={`${int(rows.length)} customer(s) in visit order`}
          actions={
            <>
              <Button size="sm" variant={groupByCity ? "subtle" : "ghost"} onClick={() => setGroupByCity((g) => !g)} disabled={dirty}>
                {groupByCity ? "Show visit order" : "Group by city"}
              </Button>
              {canManage && dirty && (
                <>
                  <Button size="sm" variant="ghost" icon={Undo2} onClick={() => setOrder(null)}>
                    Discard
                  </Button>
                  <Button size="sm" variant="primary" icon={Save} loading={busy} onClick={() => void saveOrder()}>
                    Save order
                  </Button>
                </>
              )}
            </>
          }
        />
        <QueryGate query={assigned} rows={5}>
          {rows.length === 0 ? (
            <EmptyState icon={Users} title="No customers on this route yet" description="Search for customers on the right and add them. New customers are added to the end of the visit order." />
          ) : groupByCity ? (
            <div className="divide-y divide-border">
              {grouped.map(([city, list]) => (
                <div key={city} className="px-4 py-3">
                  <div className="mb-2 flex items-center gap-2 text-[13px] font-semibold text-fg">
                    {city} <Badge>{list.length}</Badge>
                  </div>
                  <ul className="space-y-1 text-[13px]">
                    {list.map((r) => (
                      <li key={r.customer.id} className="flex gap-2">
                        <span className="w-6 text-right tnum text-fg-subtle">{r.visit_sequence}</span>
                        <span className="font-mono text-[12px] text-fg-muted">{r.customer.code}</span>
                        <span className="text-fg">{r.customer.name}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              ))}
            </div>
          ) : (
            <ol className="divide-y divide-border">
              {rows.map((r, i) => (
                <li key={r.customer.id} className={cn("flex items-center gap-3 px-4 py-2.5", dirty && "bg-accent-soft/30")}>
                  {canManage ? (
                    <input
                      aria-label={`Visit position of ${r.customer.name}`}
                      type="number"
                      min={1}
                      max={rows.length}
                      value={i + 1}
                      onChange={(e) => setPosition(i, Number(e.target.value))}
                      className="h-8 w-14 rounded-md border border-border bg-surface text-center text-[13px] tnum"
                    />
                  ) : (
                    <span className="w-8 text-center tnum text-fg-muted">{i + 1}</span>
                  )}
                  <div className="min-w-0 flex-1">
                    <div className="truncate font-medium text-fg">
                      <span className="mr-2 font-mono text-[12px] text-fg-muted">{r.customer.code}</span>
                      {r.customer.name}
                    </div>
                    <div className="truncate text-[12px] text-fg-muted">
                      {[r.customer.address, r.customer.city, r.customer.phone].filter(Boolean).join(" · ") || "No address recorded"}
                    </div>
                  </div>
                  {r.customer.status !== "active" && <StatusBadge status={r.customer.status} />}
                  {canManage && (
                    <div className="flex shrink-0 items-center">
                      <IconButton icon={ArrowUp} label="Move up" disabled={i === 0} onClick={() => move(i, -1)} />
                      <IconButton icon={ArrowDown} label="Move down" disabled={i === rows.length - 1} onClick={() => move(i, 1)} />
                      <IconButton icon={Trash2} label={`Remove ${r.customer.name}`} disabled={dirty} onClick={() => setRemoving(r)} />
                    </div>
                  )}
                </li>
              ))}
            </ol>
          )}
        </QueryGate>
        {dirty && (
          <div className="border-t border-border px-4 py-2 text-[12px] text-warning">
            <ListOrdered className="mr-1 inline size-3.5" aria-hidden /> Visit order changed — save to keep it.
          </div>
        )}
      </Card>

      {canManage ? <CustomerPicker route={route} disabled={route.status !== "active"} /> : null}

      <ConfirmDialog
        open={!!removing}
        onCancel={() => setRemoving(null)}
        onConfirm={() => void remove()}
        title="Remove customer from route?"
        message={
          removing ? (
            <>
              <strong>{removing.customer.name}</strong> will become unassigned. The assignment is kept in the route history.
            </>
          ) : null
        }
        confirmLabel="Remove"
        tone="danger"
      />
    </div>
  );
}

function CustomerPicker({ route, disabled }: { route: SalesRoute; disabled: boolean }) {
  const toast = useToast();
  const [search, setSearch] = useState("");
  const [debounced, setDebounced] = useState("");
  const [city, setCity] = useState("");
  const [scope, setScope] = useState<"unassigned" | "any">("unassigned");
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search.trim()), 300);
    return () => clearTimeout(t);
  }, [search]);

  const cities = useQuery<string[]>(`${PATHS.routeCustomers}:cities`, async () => (await api.get<{ data: string[] }>(`${PATHS.routeCustomers}/cities`)).data);
  const query = { assignment: scope, search: debounced, city, exclude_route_id: route.id, per_page: 50, sort: "name" };
  const candidates = useQuery<{ rows: RouteCustomerSearchRow[]; total: number }>(`${PATHS.routeCustomers}:${JSON.stringify(query)}`, async () => {
    const res = await api.get<{ data: RouteCustomerSearchRow[]; meta: { total: number } }>(PATHS.routeCustomers, query);
    return { rows: res.data, total: res.meta.total };
  });

  const toggle = (id: string) =>
    setSelected((s) => {
      const n = new Set(s);
      if (n.has(id)) n.delete(id);
      else n.add(id);
      return n;
    });
  const rows = candidates.data?.rows ?? [];
  const allSelected = rows.length > 0 && rows.every((r) => selected.has(r.id));
  const moving = rows.filter((r) => selected.has(r.id) && r.sales_route).length;

  const assign = async () => {
    setBusy(true);
    try {
      const res = await api.post<{ data: { assigned: number; moved: number; unchanged: number } }>(`${PATHS.routes}/${route.id}/customers`, {
        customer_ids: [...selected],
      });
      invalidateRoutes();
      setSelected(new Set());
      const { assigned, moved } = res.data;
      toast.success("Customers added", `${assigned} newly assigned${moved ? `, ${moved} moved from another route` : ""}.`);
    } catch (err) {
      toast.error("Could not add customers", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card>
      <CardHeader
        title="Add customers"
        description={scope === "unassigned" ? "Active customers that are not on any route" : "All active customers not on this route"}
        actions={
          <Button size="sm" variant="primary" icon={UserPlus} disabled={disabled || selected.size === 0} loading={busy} onClick={() => void assign()}>
            Add {selected.size || ""}
          </Button>
        }
      />
      <div className="space-y-2 border-b border-border px-4 py-3">
        {disabled && <Notice tone="warning">This route is inactive. Activate it before adding customers.</Notice>}
        <SearchInput value={search} onChange={setSearch} placeholder="Name, code, phone, address or city" />
        <div className="grid grid-cols-2 gap-2">
          <Select aria-label="Which customers" value={scope} onChange={(e) => setScope(e.target.value as "unassigned" | "any")}>
            <option value="unassigned">Unassigned only</option>
            <option value="any">Include other routes</option>
          </Select>
          <Select aria-label="City" value={city} onChange={(e) => setCity(e.target.value)}>
            <option value="">All cities</option>
            {(cities.data ?? []).map((c) => (
              <option key={c} value={c}>
                {c}
              </option>
            ))}
          </Select>
        </div>
        {moving > 0 && (
          <p className="text-[12px] text-warning">
            {moving} selected customer(s) are on another route and will be moved here. Their previous assignment stays in the history.
          </p>
        )}
      </div>
      <QueryGate query={candidates} rows={6}>
        {rows.length === 0 ? (
          <EmptyState icon={MapPinOff} title={scope === "unassigned" ? "No unassigned customers found" : "No customers found"} description="Change the search or city filter." />
        ) : (
          <div>
            <label className="flex items-center gap-2 border-b border-border px-4 py-2 text-[12px] text-fg-muted">
              <input
                type="checkbox"
                checked={allSelected}
                onChange={() => setSelected((s) => (allSelected ? new Set([...s].filter((id) => !rows.some((r) => r.id === id))) : new Set([...s, ...rows.map((r) => r.id)])))}
              />
              Select all shown ({rows.length}
              {candidates.data && candidates.data.total > rows.length ? ` of ${int(candidates.data.total)} — refine the search to see more` : ""})
            </label>
            <ul className="max-h-[520px] divide-y divide-border overflow-y-auto scrollbar-thin">
              {rows.map((r) => (
                <li key={r.id}>
                  <label className="flex cursor-pointer items-start gap-3 px-4 py-2.5 hover:bg-surface-2">
                    <input type="checkbox" className="mt-1" checked={selected.has(r.id)} onChange={() => toggle(r.id)} />
                    <div className="min-w-0 flex-1">
                      <div className="truncate font-medium text-fg">
                        <span className="mr-2 font-mono text-[12px] text-fg-muted">{r.code}</span>
                        {r.name}
                      </div>
                      <div className="truncate text-[12px] text-fg-muted">{[r.address, r.city, r.phone].filter(Boolean).join(" · ") || "No address recorded"}</div>
                    </div>
                    {r.sales_route ? <Badge tone="warning">{r.sales_route.code}</Badge> : <Badge tone="info">Unassigned</Badge>}
                  </label>
                </li>
              ))}
            </ul>
          </div>
        )}
      </QueryGate>
    </Card>
  );
}
