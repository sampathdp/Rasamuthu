"use client";

import { ExternalLink, FileText, MapPin, MapPinOff, Users } from "lucide-react";
import { useMemo, useState } from "react";
import { GpsMap, type MapMarker } from "@/components/erp/gps-map";
import { StatusBadge } from "@/components/ui/badge";
import { Button, ButtonLink } from "@/components/ui/button";
import { Card, CardBody } from "@/components/ui/card";
import { SearchInput, Select } from "@/components/ui/form";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { useCustomers } from "@/lib/api/resources";
import type { Customer, Ref } from "@/lib/api/types";
import { cn } from "@/lib/cn";
import { int } from "@/lib/format";
import { useHashRoute } from "@/lib/use-hash-route";
import { cityOf, locationOf } from "./customer-location";

const ACTIVE = "#2563eb";
const INACTIVE = "#6b7280";
const SELECTED = "#dc2626";
/** Above this many customers pins hide each other, so dots are drawn. */
const MAX_PINS = 100;

type Located = { customer: Customer; at: [number, number] };

/** The distinct routes or representatives of the customers, by name. */
function choices(customers: Customer[], pick: (c: Customer) => Ref | null | undefined): Ref[] {
  const found = new Map<string, Ref>();
  for (const c of customers) {
    const ref = pick(c);
    if (ref) found.set(ref.id, ref);
  }
  return [...found.values()].sort((a, b) => (a.name ?? "").localeCompare(b.name ?? ""));
}

/** Every customer with a saved location, on a map. `/customers/map#<id>` opens at one customer. */
export function CustomerMapView() {
  const customers = useCustomers();
  const [[linkedId]] = useHashRoute();
  const [q, setQ] = useState("");
  const [route, setRoute] = useState("");
  const [rep, setRep] = useState("");
  const [status, setStatus] = useState("");
  const [missing, setMissing] = useState(false);
  // undefined: nothing chosen here yet, so the customer in the address is selected.
  const [picked, setPicked] = useState<string | null | undefined>(undefined);
  // The customer the map is zoomed to. `turn` zooms again when the same one is chosen twice.
  const [zoomed, setZoomed] = useState<{ id: string | null; turn: number } | null>(null);
  const selectedId = picked === undefined ? (linkedId ?? null) : picked;
  const zoomedId = zoomed ? zoomed.id : (linkedId ?? null);

  const all = useMemo(() => customers.data ?? [], [customers.data]);
  const routes = useMemo(() => choices(all, (c) => c.sales_route), [all]);
  const reps = useMemo(() => choices(all, (c) => c.sales_representative), [all]);
  const marked = useMemo(() => all.filter(locationOf).length, [all]);

  const { located, unlocated } = useMemo(() => {
    const term = q.trim().toLowerCase();
    const located: Located[] = [];
    const unlocated: Customer[] = [];
    for (const customer of all) {
      if (term && ![customer.name, customer.code, customer.business_name, customer.phone, cityOf(customer)].some((f) => (f ?? "").toLowerCase().includes(term))) continue;
      if (route && (route === "none" ? customer.sales_route : customer.sales_route?.id !== route)) continue;
      if (rep && customer.sales_representative?.id !== rep) continue;
      if (status && customer.status !== status) continue;
      const at = locationOf(customer);
      if (at) located.push({ customer, at });
      else unlocated.push(customer);
    }
    return { located, unlocated };
  }, [all, q, route, rep, status]);

  const markers: MapMarker[] = useMemo(
    () =>
      located.map(({ customer: c, at: [lat, lng] }) => {
        const selected = c.id === selectedId;
        return {
          lat,
          lng,
          title: c.name,
          details: [[c.code, c.phone].filter(Boolean).join(" · "), [cityOf(c), c.sales_route?.name].filter(Boolean).join(" · ")].filter(Boolean),
          label: selected ? c.name : undefined,
          color: selected ? SELECTED : c.status === "active" ? ACTIVE : INACTIVE,
          pin: selected || located.length <= MAX_PINS,
          emphasis: selected,
          onSelect: () => setPicked(c.id),
        };
      }),
    [located, selectedId],
  );

  const target = located.find((l) => l.customer.id === zoomedId);
  const fitTo = useMemo(() => (target ? [target.at] : located.map((l) => l.at)), [target, located]);
  const fitKey = target ? `${target.customer.id}:${zoomed?.turn ?? 0}` : `all:${zoomed?.turn ?? 0}:${located.map((l) => l.customer.id).join()}`;
  const selected = located.find((l) => l.customer.id === selectedId);

  const show = (id: string | null) => {
    setPicked(id);
    setZoomed((z) => ({ id, turn: (z?.turn ?? 0) + 1 }));
  };
  /** A changed filter shows all its results again. */
  const filter = (set: (value: string) => void) => (value: string) => {
    set(value);
    show(null);
  };
  const listed = missing ? unlocated : located.map((l) => l.customer);

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Master Data" }, { label: "Customers", href: "/customers" }, { label: "Map" }]}
        title="Customer Map"
        description="Saved shop locations. Representatives save a location from the mobile app when they bill a customer."
        actions={
          <ButtonLink href="/customers" icon={Users}>
            Customer list
          </ButtonLink>
        }
      />
      <QueryGate query={customers}>
        <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3">
          <StatCard label="Total customers" value={int(all.length)} icon={Users} />
          <StatCard label="Location marked" value={int(marked)} icon={MapPin} tone="success" />
          <StatCard label="No location yet" value={int(all.length - marked)} icon={MapPinOff} tone="warning" />
        </div>
        <Card>
          <Toolbar right={<span className="tnum">{located.length} on the map</span>}>
            <SearchInput value={q} onChange={filter(setQ)} placeholder="Search name, code, phone, city…" className="sm:w-72" label="Search customers" />
            <Select aria-label="Filter by route" value={route} onChange={(e) => filter(setRoute)(e.target.value)} className="sm:w-48">
              <option value="">All routes</option>
              <option value="none">No route</option>
              {routes.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.name}
                </option>
              ))}
            </Select>
            <Select aria-label="Filter by sales representative" value={rep} onChange={(e) => filter(setRep)(e.target.value)} className="sm:w-48">
              <option value="">All representatives</option>
              {reps.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.name}
                </option>
              ))}
            </Select>
            <Select aria-label="Filter by status" value={status} onChange={(e) => filter(setStatus)(e.target.value)} className="sm:w-32">
              <option value="">Any status</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </Select>
          </Toolbar>
          <CardBody>
            <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_320px]">
              <div className="min-w-0">
                <GpsMap markers={markers} height={560} fitTo={fitTo} fitKey={fitKey} label="Map of customer locations" emptyLabel="No customer here has a saved location." />
                <div className="mt-2 flex flex-wrap gap-3 text-[12px] text-fg-muted">
                  {[["Active", ACTIVE], ["Inactive", INACTIVE], ["Selected", SELECTED]].map(([label, color]) => (
                    <span key={label} className="flex items-center gap-1">
                      <span className="inline-block size-2.5 rounded-full" style={{ background: color }} /> {label}
                    </span>
                  ))}
                </div>
              </div>
              <div className="flex min-w-0 flex-col gap-3">
                {selected && (
                  <div className="rounded-lg border border-border bg-surface-2/60 p-3 text-[13px]">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0 font-medium text-fg">{selected.customer.name}</div>
                      <StatusBadge status={selected.customer.status} />
                    </div>
                    <div className="text-fg-muted">{[selected.customer.code, selected.customer.phone].filter(Boolean).join(" · ")}</div>
                    <div className="text-fg-muted">Route: {selected.customer.sales_route?.name ?? "None"}</div>
                    <div className="text-fg-muted">Sales rep: {selected.customer.sales_representative?.name ?? "Not assigned"}</div>
                    <div className="mt-2 flex flex-wrap gap-2">
                      <ButtonLink size="sm" icon={FileText} href={`/customers#statement/${selected.customer.id}`}>
                        Report
                      </ButtonLink>
                      <a
                        href={`https://www.google.com/maps/search/?api=1&query=${selected.at.join(",")}`}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1.5 px-2 text-[13px] font-medium text-accent hover:underline"
                      >
                        <ExternalLink className="size-3.5" aria-hidden /> Google Maps
                      </a>
                    </div>
                  </div>
                )}
                <div role="group" aria-label="Customers listed" className="grid grid-cols-2 gap-2">
                  <Button size="sm" variant={missing ? "secondary" : "subtle"} aria-pressed={!missing} onClick={() => setMissing(false)}>
                    Marked ({located.length})
                  </Button>
                  <Button size="sm" variant={missing ? "subtle" : "secondary"} aria-pressed={missing} onClick={() => setMissing(true)}>
                    Not marked ({unlocated.length})
                  </Button>
                </div>
                <ul className="max-h-[420px] divide-y divide-border overflow-y-auto rounded-lg border border-border">
                  {listed.length === 0 && <li className="p-4 text-center text-[13px] text-fg-muted">No customers here.</li>}
                  {listed.map((c) => {
                    const text = (
                      <>
                        <span className="block truncate text-[13px] font-medium text-fg">{c.name}</span>
                        <span className="block truncate text-[12px] text-fg-muted">{[c.code, cityOf(c), c.sales_route?.name].filter(Boolean).join(" · ")}</span>
                      </>
                    );
                    return (
                      <li key={c.id}>
                        {missing ? (
                          <div className="px-3 py-2">{text}</div>
                        ) : (
                          <button
                            type="button"
                            aria-pressed={c.id === selectedId}
                            onClick={() => show(c.id)}
                            className={cn("block w-full px-3 py-2 text-left hover:bg-surface-2 focus-visible:bg-surface-2", c.id === selectedId && "bg-accent-soft")}
                          >
                            {text}
                          </button>
                        )}
                      </li>
                    );
                  })}
                </ul>
              </div>
            </div>
          </CardBody>
        </Card>
      </QueryGate>
    </>
  );
}
