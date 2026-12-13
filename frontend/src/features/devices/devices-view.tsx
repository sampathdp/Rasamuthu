"use client";

import { Ban, CheckCircle2, Clock, RefreshCw, ShieldCheck, Smartphone, UserCheck } from "lucide-react";
import { useMemo, useState } from "react";
import { Badge, type Tone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field, Select, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { PageHeader, StatCard } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, useReps } from "@/lib/api/resources";
import type { MobileDevice, MobileDeviceStatus } from "@/lib/api/types";
import { dateTime, int } from "@/lib/format";
import { useLatestMobileRelease } from "@/lib/mobile-release";
import { MobileAppCard } from "./mobile-app-card";

const STATUS: Record<MobileDeviceStatus, { label: string; tone: Tone }> = {
  pending: { label: "Pending approval", tone: "warning" },
  active: { label: "Active", tone: "success" },
  blocked: { label: "Blocked", tone: "danger" },
  retired: { label: "Retired", tone: "neutral" },
};

function useDevices() {
  return useQuery<MobileDevice[]>(`${PATHS.mobileDevices}:all`, () => fetchAll<MobileDevice>(PATHS.mobileDevices));
}

/** Mobile devices: approve phones that registered with the ERP, assign them to a representative, or block them. */
export function MobileDevicesView() {
  const devices = useDevices();
  const [statusFilter, setStatusFilter] = useState<"" | MobileDeviceStatus>("");
  const [approving, setApproving] = useState<MobileDevice | null>(null);
  const [blocking, setBlocking] = useState<MobileDevice | null>(null);

  const all = useMemo(() => devices.data ?? [], [devices.data]);
  const rows = statusFilter ? all.filter((d) => d.status === statusFilter) : all;
  const count = (s: MobileDeviceStatus) => all.filter((d) => d.status === s).length;
  const latestApp = useLatestMobileRelease().data;

  const columns: Column<MobileDevice>[] = [
    {
      key: "device",
      header: "Device",
      sortValue: (d) => d.model ?? "",
      cell: (d) => (
        <div className="min-w-0">
          <div className="font-medium text-fg">{d.model ?? "Unknown model"}</div>
          <div className="font-mono text-[11px] text-fg-muted">{d.id}</div>
          <div className="text-[12px] text-fg-subtle">
            {[d.platform, d.os_version, d.app_version && `app ${d.app_version}`].filter(Boolean).join(" · ")}
          </div>
          {latestApp && d.app_version && d.app_version !== latestApp.version && d.status !== "retired" && (
            <Badge tone="warning" className="mt-1">
              Update to {latestApp.version}
            </Badge>
          )}
        </div>
      ),
    },
    {
      key: "status",
      header: "Status",
      sortValue: (d) => d.status,
      cell: (d) => (
        <Badge tone={STATUS[d.status].tone} dot>
          {STATUS[d.status].label}
        </Badge>
      ),
    },
    {
      key: "rep",
      header: "Assigned representative",
      sortValue: (d) => d.sales_representative?.code ?? "",
      cell: (d) =>
        d.sales_representative ? (
          <div>
            <div className="text-fg">{d.sales_representative.name}</div>
            <div className="font-mono text-[11px] text-fg-muted">{d.sales_representative.code}</div>
          </div>
        ) : (
          <span className="text-fg-subtle">Not assigned</span>
        ),
    },
    {
      key: "registered",
      header: "Registered by",
      hideBelow: "md",
      sortValue: (d) => d.registered_at ?? "",
      cell: (d) => (
        <div>
          <div className="text-fg">{d.registered_by?.name ?? "—"}</div>
          <div className="text-[12px] text-fg-muted">{d.registered_at ? dateTime(d.registered_at) : ""}</div>
        </div>
      ),
    },
    {
      key: "seen",
      header: "Last seen",
      hideBelow: "lg",
      sortValue: (d) => d.last_seen_at ?? "",
      cell: (d) => (d.last_seen_at ? dateTime(d.last_seen_at) : <span className="text-fg-subtle">Never</span>),
    },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (d) => (
        <div className="flex justify-end gap-1.5">
          {d.status === "pending" && (
            <Button size="sm" variant="primary" icon={CheckCircle2} onClick={() => setApproving(d)}>
              Approve
            </Button>
          )}
          {d.status === "active" && (
            <Button size="sm" icon={UserCheck} onClick={() => setApproving(d)}>
              Reassign
            </Button>
          )}
          {d.status === "blocked" && (
            <Button size="sm" icon={ShieldCheck} onClick={() => setApproving(d)}>
              Reactivate
            </Button>
          )}
          {d.status !== "blocked" && d.status !== "retired" && (
            <Button size="sm" variant="ghost" icon={Ban} onClick={() => setBlocking(d)}>
              Block
            </Button>
          )}
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title="Mobile Devices"
        description="Phones register themselves when a representative first signs in. Approve each one and assign it to a representative before it can submit invoices or share location."
        crumbs={[{ label: "Sales & Distribution" }, { label: "Mobile Devices" }]}
        actions={
          <Button icon={RefreshCw} loading={devices.loading} onClick={() => void devices.refetch()}>
            Refresh
          </Button>
        }
      />
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Devices" value={int(all.length)} icon={Smartphone} />
        <StatCard label="Pending approval" value={int(count("pending"))} icon={Clock} tone="warning" />
        <StatCard label="Active" value={int(count("active"))} icon={CheckCircle2} tone="success" />
        <StatCard label="Blocked" value={int(count("blocked"))} icon={Ban} tone="info" />
      </div>
      <MobileAppCard />
      <QueryGate query={devices}>
        <Card>
          <CardHeader
            title="Registered devices"
            description="Pending devices are listed first. The device ID matches the one shown on the phone's waiting screen."
          />
          <CardBody>
            <div className="mb-3 max-w-xs">
              <Select aria-label="Status" value={statusFilter} onChange={(e) => setStatusFilter(e.target.value as "" | MobileDeviceStatus)}>
                <option value="">Any status</option>
                {(Object.keys(STATUS) as MobileDeviceStatus[]).map((s) => (
                  <option key={s} value={s}>
                    {STATUS[s].label}
                  </option>
                ))}
              </Select>
            </div>
            <DataTable
              rows={rows}
              columns={columns}
              rowKey={(d) => d.id}
              pageSize={25}
              empty={<EmptyState icon={Smartphone} title="No devices" description="A phone appears here after a representative signs in to the mobile app." />}
            />
          </CardBody>
        </Card>
      </QueryGate>
      <ApproveDialog device={approving} onClose={() => setApproving(null)} />
      <BlockDialog device={blocking} onClose={() => setBlocking(null)} />
    </>
  );
}

function ApproveDialog({ device, onClose }: { device: MobileDevice | null; onClose: () => void }) {
  const reps = useReps();
  const toast = useToast();
  const [repId, setRepId] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [lastDevice, setLastDevice] = useState<string | null>(null);

  // Reset the form whenever a different device is opened.
  if (device && device.id !== lastDevice) {
    setLastDevice(device.id);
    setRepId(device.sales_representative?.id ?? suggestedRep(device, reps.data) ?? "");
    setError(null);
  }

  const activeReps = (reps.data ?? []).filter((r) => r.status === "active");
  const chosen = activeReps.find((r) => r.id === repId);
  const isApproval = device?.status !== "active";

  async function submit() {
    if (!device) return;
    if (!repId) {
      setError("Choose the representative who will use this phone.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.post(`${PATHS.mobileDevices}/${device.id}/approve`, { sales_representative_id: repId });
      invalidate(PATHS.mobileDevices);
      toast.success(isApproval ? "Device approved" : "Device reassigned", chosen ? `Assigned to ${chosen.name}.` : undefined);
      onClose();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog
      open={device !== null}
      onClose={onClose}
      title={device?.status === "pending" ? "Approve device" : device?.status === "blocked" ? "Reactivate device" : "Reassign device"}
      description={device ? `${device.model ?? "Unknown model"} · ${device.id}` : undefined}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" icon={CheckCircle2} loading={saving} onClick={() => void submit()}>
            {isApproval ? "Approve and assign" : "Save assignment"}
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {device?.registered_by && (
          <p className="text-[13px] text-fg-muted">
            Registered by <span className="font-medium text-fg">{device.registered_by.name}</span> ({device.registered_by.username})
            {device.registered_at ? ` on ${dateTime(device.registered_at)}` : ""}.
          </p>
        )}
        <Field label="Sales representative" required error={error ?? undefined} hint="Only this representative's login can sync invoices and GPS through the phone.">
          {(props) => (
            <Select {...props} value={repId} onChange={(e) => setRepId(e.target.value)}>
              <option value="">Choose a representative…</option>
              {activeReps.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.code} · {r.name}
                  {r.user ? ` (${r.user.username})` : " (no login)"}
                </option>
              ))}
            </Select>
          )}
        </Field>
        {chosen && !chosen.user && (
          <Notice tone="warning" title="This representative has no user login">
            Give them a login before they use the phone, otherwise they cannot sign in to the app.
          </Notice>
        )}
      </div>
    </Dialog>
  );
}

/** The representative whose login registered the phone, when there is one. */
function suggestedRep(device: MobileDevice, reps: { id: string; user?: { id: string } | null }[] | undefined): string | undefined {
  if (!device.registered_by) return undefined;
  return reps?.find((r) => r.user?.id === device.registered_by?.id)?.id;
}

function BlockDialog({ device, onClose }: { device: MobileDevice | null; onClose: () => void }) {
  const toast = useToast();
  const [reason, setReason] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!device) return;
    if (!reason.trim()) {
      setError("Give a reason, for example: phone lost or replaced.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.post(`${PATHS.mobileDevices}/${device.id}/block`, { reason: reason.trim() });
      invalidate(PATHS.mobileDevices);
      toast.success("Device blocked", "The phone is signed out and can no longer sync.");
      setReason("");
      onClose();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog
      open={device !== null}
      onClose={onClose}
      size="sm"
      title="Block device"
      description={device ? `${device.model ?? "Unknown model"} · ${device.id}` : undefined}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="danger" icon={Ban} loading={saving} onClick={() => void submit()}>
            Block device
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-3">
        <p className="text-[13px] text-fg-muted">
          Blocking signs the phone out at once and stops it syncing. Invoices still waiting on the phone stay there until it is reactivated.
        </p>
        <Field label="Reason" required error={error ?? undefined}>
          {(props) => <Textarea {...props} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />}
        </Field>
      </div>
    </Dialog>
  );
}
