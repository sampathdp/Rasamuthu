"use client";

import { ArrowLeft, CheckCheck, ClipboardList, Eye, Info, Plus, Printer, Send, Truck } from "lucide-react";
import { useMemo, useState } from "react";
import { DocumentSheet } from "@/components/erp/document";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, SearchInput, Select } from "@/components/ui/form";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, useIssuer, useVehicles } from "@/lib/api/resources";
import type { LoadingSheet, LoadingSheetType } from "@/lib/api/types";
import { date, dateTime, int, qty, num } from "@/lib/format";
import { useHashRoute } from "@/lib/use-hash-route";
import { useSession } from "@/lib/session";
import { LoadingSheetEditor } from "./loading-sheet-editor";

export const SHEET_TYPE_LABEL: Record<LoadingSheetType, string> = { load: "Loading sheet", return: "Return sheet", damage: "Damaged goods sheet" };

export function useLoadingSheet(id: string | undefined) {
  return useQuery<LoadingSheet>(id ? `${PATHS.loadingSheets}:${id}` : null, async () => (await api.get<{ data: LoadingSheet }>(`${PATHS.loadingSheets}/${id}`)).data);
}

export function LoadingSheetsView() {
  const [route, go] = useHashRoute();
  const [view, id] = route;
  const { can } = useSession();

  if (view === "new" && can("inventory.transfer")) return <LoadingSheetEditor key="new" onExit={() => go("")} onSaved={(s) => go(`view/${s.id}`)} />;
  if (view === "view" && id) return <SheetDetail key={id} id={id} go={go} />;
  return <SheetList go={go} />;
}

function SheetDetail({ id, go }: { id: string; go: (h: string) => void }) {
  const sheet = useLoadingSheet(id);
  return <QueryGate query={sheet}>{sheet.data && <SheetDocument sheet={sheet.data} onBack={() => go("")} />}</QueryGate>;
}

function typeText(s: LoadingSheet) {
  return s.type ? SHEET_TYPE_LABEL[s.type] : "Loading sheet";
}

function SheetDocument({ sheet, onBack }: { sheet: LoadingSheet; onBack: () => void }) {
  const toast = useToast();
  const { can } = useSession();
  const issuer = useIssuer();
  const [confirm, setConfirm] = useState<null | "issue" | "receive">(null);
  const [busy, setBusy] = useState(false);
  const items = sheet.items ?? [];
  const draft = sheet.status === "draft";
  const pending = sheet.confirmation_status === "pending";
  const vehicleText = sheet.vehicle ? sheet.vehicle.registration_number : "—";

  const run = async (action: "issue" | "confirm") => {
    setBusy(true);
    try {
      await api.post(`${PATHS.loadingSheets}/${sheet.id}/${action}`);
      invalidate(PATHS.loadingSheets, PATHS.stockDashboard, ...(action === "issue" ? [PATHS.balances, PATHS.movements] : []));
      toast.success(action === "issue" ? "Sheet issued" : "Receipt confirmed", sheet.sheet_number);
    } catch (err) {
      toast.error(action === "issue" ? "Sheet not issued" : "Receipt not confirmed", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirm(null);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Loading Sheets", href: "/inventory/loading-sheets" }, { label: sheet.sheet_number }]}
        title={sheet.sheet_number}
        description={`${typeText(sheet)} · ${sheet.source_warehouse?.name ?? ""} → ${sheet.destination_warehouse?.name ?? ""}`}
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={onBack}>
              Back
            </Button>
            <Button icon={Printer} onClick={() => window.print()}>
              Print
            </Button>
            {draft && can("inventory.transfer") && (
              <Button variant="primary" icon={Send} loading={busy && confirm === "issue"} onClick={() => setConfirm("issue")}>
                Issue sheet
              </Button>
            )}
            {pending && can("inventory.loading_sheets.confirm") && (
              <Button variant="primary" icon={CheckCheck} loading={busy && confirm === "receive"} onClick={() => setConfirm("receive")}>
                Confirm receipt
              </Button>
            )}
          </>
        }
      />

      {draft && (
        <Notice tone="warning" icon={Info} title="Draft: stock not yet moved" className="no-print mb-4">
          Issue this sheet to move the quantities.
        </Notice>
      )}
      {pending && (
        <Notice tone="warning" icon={Info} title="Waiting for the representative" className="no-print mb-4">
          Stock is already in the vehicle. The representative confirms that the goods were received as listed.
        </Notice>
      )}

      <DocumentSheet
        issuer={issuer}
        docTitle={typeText(sheet)}
        docNumber={sheet.sheet_number}
        status={sheet.confirmation_status ? <StatusBadge status={sheet.confirmation_status} /> : <StatusBadge status={sheet.status} />}
        parties={[
          { title: "Sales representative", lines: [sheet.sales_representative?.name ?? "—", sheet.sales_representative?.code ?? ""] },
          { title: "Vehicle", lines: [vehicleText, sheet.vehicle?.code ?? ""] },
        ]}
        meta={[
          ["Date & time", dateTime(sheet.issued_at ?? sheet.created_at)],
          ["From", sheet.source_warehouse?.name ?? "—"],
          ["To", sheet.destination_warehouse?.name ?? "—"],
          ["Issued by", sheet.issued_by?.name ?? "—"],
          ["Received by", sheet.received_by ? `${sheet.received_by.name} (${dateTime(sheet.confirmed_at)})` : "—"],
          ["Confirmation", sheet.confirmation_status ? (sheet.confirmation_status === "confirmed" ? "Confirmed" : "Pending") : "—"],
        ]}
        notes={[sheet.reason ? `Reason: ${sheet.reason}` : "", sheet.notes ?? ""].filter(Boolean).join("\n") || undefined}
        totals={null}
        signatures={["Issued by", "Received by"]}
        footerNote={`Transfer ${sheet.transfer_number}`}
      >
        <div className="relative overflow-x-auto">
          <table className="w-full min-w-[480px] text-[13px]">
            <thead>
              <tr className="border-b border-fg text-left text-[11px] font-semibold uppercase tracking-wider">
                <th className="py-2 pr-2">#</th>
                <th className="py-2 pr-2">Product</th>
                <th className="py-2 text-right">Quantity</th>
              </tr>
            </thead>
            <tbody>
              {items.map((l) => (
                <tr key={l.line_number} className="border-b border-border">
                  <td className="py-2 pr-2 text-fg-subtle tnum">{l.line_number}</td>
                  <td className="py-2 pr-2">
                    <div className="font-medium">{l.product.name}</div>
                    <div className="font-mono text-[11px] text-fg-subtle">{l.product.code}</div>
                  </td>
                  <td className="py-2 text-right font-medium tnum">
                    {qty(num(l.quantity))} <span className="text-fg-subtle">{l.unit}</span>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </DocumentSheet>

      <ConfirmDialog
        open={confirm === "issue"}
        onCancel={() => setConfirm(null)}
        onConfirm={() => void run("issue")}
        title="Issue this sheet?"
        confirmLabel="Issue sheet"
        message={`${items.length} line${items.length === 1 ? "" : "s"} will move from ${sheet.source_warehouse?.name} to ${sheet.destination_warehouse?.name} now.`}
      />
      <ConfirmDialog
        open={confirm === "receive"}
        onCancel={() => setConfirm(null)}
        onConfirm={() => void run("confirm")}
        title="Confirm receipt?"
        confirmLabel="Confirm receipt"
        message="You confirm that the vehicle was loaded with the goods and quantities on this sheet."
      />
    </>
  );
}

function SheetList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const vehicles = useVehicles();
  const [q, setQ] = useState("");
  const [type, setType] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [vehicle, setVehicle] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const filters = { type: type || undefined, confirmation_status: confirmation || undefined, vehicle_id: vehicle || undefined, date_from: from || undefined, date_to: to || undefined };
  const sheets = useQuery<LoadingSheet[]>(`${PATHS.loadingSheets}:list:${JSON.stringify(filters)}`, () => fetchAll<LoadingSheet>(PATHS.loadingSheets, filters, 100, 10));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (sheets.data ?? []).filter((s) => !t || [s.sheet_number, s.vehicle?.registration_number ?? "", s.sales_representative?.name ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [sheets.data, q]);
  const pending = (sheets.data ?? []).filter((s) => s.confirmation_status === "pending").length;
  const filtersOn = !!(q || type || confirmation || vehicle || from || to);

  const columns: Column<LoadingSheet>[] = [
    { key: "number", header: "Sheet no.", sortValue: (s) => s.sheet_number, cell: (s) => <span className="font-mono text-[12px] font-medium text-accent">{s.sheet_number}</span> },
    { key: "date", header: "Date", sortValue: (s) => s.transfer_date + (s.created_at ?? ""), cell: (s) => <span className="tnum">{date(s.transfer_date)}</span> },
    { key: "type", header: "Type", sortValue: (s) => s.type ?? "", cell: (s) => (s.type ? SHEET_TYPE_LABEL[s.type].replace(" sheet", "") : "—") },
    {
      key: "vehicle",
      header: "Vehicle / representative",
      sortValue: (s) => s.vehicle?.registration_number ?? "",
      cell: (s) => (
        <div className="min-w-[160px]">
          <div className="font-medium">{s.vehicle?.registration_number ?? "—"}</div>
          <div className="text-[12px] text-fg-muted">{s.sales_representative?.name}</div>
        </div>
      ),
    },
    { key: "route", header: "From → To", sortValue: (s) => s.source_warehouse?.name ?? "", cell: (s) => `${s.source_warehouse?.name ?? ""} → ${s.destination_warehouse?.name ?? ""}`, hideBelow: "lg" },
    { key: "status", header: "Status", sortValue: (s) => s.status, cell: (s) => <StatusBadge status={s.status} />, hideBelow: "md" },
    { key: "confirmation", header: "Receipt", sortValue: (s) => s.confirmation_status ?? "", cell: (s) => (s.confirmation_status ? <StatusBadge status={s.confirmation_status} /> : "—") },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (s) => (
        <Button size="sm" variant="ghost" icon={Eye} aria-label={`View ${s.sheet_number}`} onClick={(e) => { e.stopPropagation(); go(`view/${s.id}`); }}>
          <span className="hidden xl:inline">View</span>
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Inventory" }, { label: "Loading Sheets" }]}
        title="Loading Sheets"
        description="Stock handed to and taken back from sales vehicles. Each sheet records who issued and who received the goods."
        actions={
          can("inventory.transfer") ? (
            <Button variant="primary" icon={Plus} onClick={() => go("new")}>
              New sheet
            </Button>
          ) : undefined
        }
      />

      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Sheets shown" value={int(rows.length)} icon={ClipboardList} tone="info" note="Matching the filters" />
        <StatCard label="Awaiting receipt" value={int(pending)} icon={Truck} tone={pending ? "warning" : "success"} note={pending ? "Issued, not yet confirmed" : "Nothing pending"} />
      </div>

      <Card>
        <Toolbar right={<span className="tnum">{rows.length} sheets</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Sheet no., vehicle, representative…" className="sm:w-64" label="Search sheets" />
          <Select aria-label="Filter by type" value={type} onChange={(e) => setType(e.target.value)} className="sm:w-40">
            <option value="">All types</option>
            <option value="load">Loads</option>
            <option value="return">Returns</option>
            <option value="damage">Damaged goods</option>
          </Select>
          <Select aria-label="Filter by receipt" value={confirmation} onChange={(e) => setConfirmation(e.target.value)} className="sm:w-36">
            <option value="">Any receipt</option>
            <option value="pending">Pending</option>
            <option value="confirmed">Confirmed</option>
          </Select>
          {can("inventory.view_all") && (
            <Select aria-label="Filter by vehicle" value={vehicle} onChange={(e) => setVehicle(e.target.value)} className="sm:w-44">
              <option value="">All vehicles</option>
              {(vehicles.data ?? []).map((x) => (
                <option key={x.id} value={x.id}>
                  {x.registration_number}
                </option>
              ))}
            </Select>
          )}
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
          {filtersOn && (
            <Button variant="ghost" size="sm" onClick={() => { setQ(""); setType(""); setConfirmation(""); setVehicle(""); setFrom(""); setTo(""); }}>
              Clear filters
            </Button>
          )}
        </Toolbar>
        <QueryGate query={sheets}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(s) => s.id}
            onRowClick={(s) => go(`view/${s.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Loading sheets"
            empty={<EmptyState icon={ClipboardList} title={filtersOn ? "No sheets match these filters" : "No loading sheets yet"} description={filtersOn ? "Adjust or clear the filters." : "Create a sheet to load a vehicle."} />}
          />
        </QueryGate>
      </Card>
    </>
  );
}
