"use client";

import { Building2, KeyRound, Pencil, ShieldCheck } from "lucide-react";
import { useState } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field, Input } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { DetailList, PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { Notice, PageSkeleton } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useBranches, useIssuer } from "@/lib/api/resources";
import type { Branch } from "@/lib/api/types";
import { COMPANY_NAME } from "@/lib/config";
import { dateTime, label } from "@/lib/format";
import { useSession } from "@/lib/session";

/* ---------------- Business & branches ---------------- */

type BranchFields = "name" | "address_line1" | "address_line2" | "city" | "district" | "phone";
const BRANCH_FIELDS: [BranchFields, string, boolean][] = [
  ["name", "Branch name", true],
  ["address_line1", "Address line 1", false],
  ["address_line2", "Address line 2", false],
  ["city", "City", false],
  ["district", "District", false],
  ["phone", "Phone", false],
];

const text = (v: unknown) => (typeof v === "string" ? v : "");

export function BusinessSettingsView() {
  const branches = useBranches();
  const issuer = useIssuer();
  const { can } = useSession();
  const [editing, setEditing] = useState<Branch | null>(null);
  const canManage = can("settings.manage");

  const columns: Column<Branch>[] = [
    { key: "code", header: "Code", sortValue: (b) => b.code, cell: (b) => <span className="font-mono text-[12px] text-fg-muted">{b.code}</span>, width: "100px" },
    {
      key: "name",
      header: "Branch",
      sortValue: (b) => b.name,
      cell: (b) => (
        <span className="inline-flex items-center gap-2 font-medium">
          {b.name}
          {b.is_head_office && <Badge tone="info">Head office</Badge>}
        </span>
      ),
    },
    { key: "address", header: "Address", cell: (b) => [text(b.address_line1), text(b.city)].filter(Boolean).join(", ") || "—", hideBelow: "md" },
    { key: "phone", header: "Phone", cell: (b) => <span className="tnum">{text(b.phone) || "—"}</span>, hideBelow: "lg" },
    { key: "status", header: "Status", cell: (b) => <StatusBadge status={b.is_active ? "active" : "inactive"} /> },
    ...(canManage
      ? [
          {
            key: "edit",
            header: <span className="sr-only">Actions</span>,
            align: "right" as const,
            cell: (b: Branch) => (
              <Button size="sm" variant="ghost" icon={Pencil} aria-label={`Edit ${b.name}`} onClick={() => setEditing(b)}>
                <span className="hidden xl:inline">Edit</span>
              </Button>
            ),
          },
        ]
      : []),
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Settings" }, { label: "Business & Branches" }]}
        title="Business & Branches"
        description="The head-office branch address and phone are printed on GRNs and invoices."
      />
      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_340px]">
        <Card>
          <CardHeader title="Branches" />
          <QueryGate query={branches}>
            <DataTable rows={branches.data ?? []} columns={columns} rowKey={(b) => b.id} initialSort={{ key: "code", dir: "asc" }} caption="Branches" />
          </QueryGate>
        </Card>
        <Card>
          <CardHeader title="Document header" description="As printed on documents" />
          <CardBody className="space-y-3">
            <div className="rounded-lg border border-border p-3 text-[13px]">
              <div className="font-display font-semibold">{issuer.name}</div>
              {issuer.lines.map((l) => (
                <div key={l} className="text-fg-muted">
                  {l}
                </div>
              ))}
            </div>
            <Notice tone="info" icon={Building2}>
              The company name ({COMPANY_NAME}) is set in the web app configuration. Branch details come from the ERP{canManage ? " and can be edited here" : ""}.
            </Notice>
          </CardBody>
        </Card>
      </div>
      {editing && <BranchDialog key={editing.id} branch={editing} onClose={() => setEditing(null)} />}
    </>
  );
}

function BranchDialog({ branch, onClose }: { branch: Branch; onClose: () => void }) {
  const toast = useToast();
  const [v, setV] = useState<Record<BranchFields, string>>(() => {
    const out = {} as Record<BranchFields, string>;
    for (const [k] of BRANCH_FIELDS) out[k] = text(branch[k]);
    return out;
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const save = async () => {
    if (!v.name.trim()) {
      setErrors({ name: "Enter the branch name." });
      return;
    }
    setBusy(true);
    try {
      const body = Object.fromEntries(BRANCH_FIELDS.map(([k]) => [k, v[k].trim() || null]));
      await api.patch(`${PATHS.branches}/${branch.id}`, body);
      invalidate(PATHS.branches);
      toast.success("Branch saved", v.name);
      onClose();
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.fieldErrors);
      toast.error("Branch not saved", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title={`Edit ${branch.name}`}
      description={`Branch ${branch.code}`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            Save branch
          </Button>
        </>
      }
    >
      <div className="@container">
        <div className="grid grid-cols-1 gap-x-4 gap-y-5 @md:grid-cols-2">
          {BRANCH_FIELDS.map(([k, labelText, required]) => (
            <Field key={k} label={labelText} required={required} error={errors[k]} span={k === "name" || k.startsWith("address") ? "full" : undefined}>
              {(p) => <Input {...p} value={v[k]} onChange={(e) => setV({ ...v, [k]: e.target.value })} invalid={!!errors[k]} />}
            </Field>
          ))}
        </div>
      </div>
    </Dialog>
  );
}

/* ---------------- User profile ---------------- */

export function ProfileSettingsView() {
  const { user, loading } = useSession();
  if (loading && !user) return <PageSkeleton rows={4} />;
  if (!user) return null;
  return (
    <>
      <PageHeader crumbs={[{ label: "Settings" }, { label: "User Profile" }]} title="User Profile" description="Your ERP account. An administrator maintains your name, roles and branch access." />
      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_380px]">
        <Card>
          <CardHeader title="Account" />
          <CardBody>
            <DetailList
              items={[
                ["Name", user.name],
                ["Username", user.username],
                ["E-mail", user.email || "—"],
                ["Phone", user.phone || "—"],
                ["Roles", user.roles?.length ? user.roles.map(label).join(", ") : "—"],
                ["Last sign-in", dateTime(user.last_login_at)],
              ]}
            />
          </CardBody>
        </Card>
        <ChangePasswordCard mustChange={user.must_change_password} />
      </div>
    </>
  );
}

function ChangePasswordCard({ mustChange }: { mustChange: boolean }) {
  const toast = useToast();
  const [v, setV] = useState({ current_password: "", password: "", password_confirmation: "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof v, val: string) => setV({ ...v, [k]: val });

  const submit = async () => {
    const e: Record<string, string> = {};
    if (!v.current_password) e.current_password = "Enter your current password.";
    if (!v.password) e.password = "Enter a new password.";
    if (v.password && v.password !== v.password_confirmation) e.password_confirmation = "The passwords do not match.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      await api.post("auth/change-password", v);
      setV({ current_password: "", password: "", password_confirmation: "" });
      invalidate("session");
      toast.success("Password changed", "Your other signed-in devices were signed out.");
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.fieldErrors);
      toast.error("Password not changed", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card>
      <CardHeader title="Change password" />
      <form
        noValidate
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        <CardBody className="space-y-4">
          {mustChange && (
            <Notice tone="warning" icon={KeyRound} title="Password change required">
              Your administrator asked you to choose a new password.
            </Notice>
          )}
          <Field label="Current password" required error={errors.current_password}>
            {(p) => <Input {...p} type="password" autoComplete="current-password" value={v.current_password} onChange={(e) => set("current_password", e.target.value)} />}
          </Field>
          <Field label="New password" required error={errors.password} hint="At least 10 characters with upper and lower case letters and a number.">
            {(p) => <Input {...p} type="password" autoComplete="new-password" value={v.password} onChange={(e) => set("password", e.target.value)} />}
          </Field>
          <Field label="Confirm new password" required error={errors.password_confirmation}>
            {(p) => <Input {...p} type="password" autoComplete="new-password" value={v.password_confirmation} onChange={(e) => set("password_confirmation", e.target.value)} />}
          </Field>
          <Notice tone="info" icon={ShieldCheck}>
            Changing your password signs out your other devices. This browser stays signed in.
          </Notice>
        </CardBody>
        <div className="flex justify-end border-t border-border px-4 py-3">
          <Button type="submit" variant="primary" icon={KeyRound} loading={busy}>
            Change password
          </Button>
        </div>
      </form>
    </Card>
  );
}
