"use client";

import { Building2, KeyRound, Pencil, Plus, ShieldCheck } from "lucide-react";
import { useState } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field, Input, Select } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { DetailList, PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { Notice, PageSkeleton } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useBranches, useCompany, useIssuer } from "@/lib/api/resources";
import type { Branch, Company } from "@/lib/api/types";
import { COMPANY_NAME } from "@/lib/config";
import { dateTime, label } from "@/lib/format";
import { useSession } from "@/lib/session";

/* ---------------- Business & branches ---------------- */

type BranchFields =
  | "name"
  | "legal_name"
  | "business_registration_number"
  | "taxpayer_identification_number"
  | "vat_registration_number"
  | "address_line1"
  | "address_line2"
  | "city"
  | "district"
  | "phone";
const BRANCH_FIELDS: [BranchFields, string, boolean][] = [
  ["name", "Branch name", true],
  ["legal_name", "Registered company name", false],
  ["business_registration_number", "Business registration no.", false],
  ["taxpayer_identification_number", "Taxpayer ID (TIN)", false],
  ["vat_registration_number", "VAT registration no.", false],
  ["address_line1", "Address line 1", false],
  ["address_line2", "Address line 2", false],
  ["city", "City", false],
  ["district", "District", false],
  ["phone", "Phone", false],
];

type CompanyFields =
  | "legal_name"
  | "trading_name"
  | "business_registration_number"
  | "taxpayer_identification_number"
  | "address_line1"
  | "address_line2"
  | "city"
  | "district"
  | "phone"
  | "email"
  | "website";
const COMPANY_FIELDS: [CompanyFields, string, boolean][] = [
  ["legal_name", "Legal name", true],
  ["trading_name", "Trading name", false],
  ["business_registration_number", "Business registration no.", false],
  ["taxpayer_identification_number", "Taxpayer ID (TIN)", false],
  ["address_line1", "Address line 1", false],
  ["address_line2", "Address line 2", false],
  ["city", "City", false],
  ["district", "District", false],
  ["phone", "Phone", false],
  ["email", "Email", false],
  ["website", "Website", false],
];
const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

const text = (v: unknown) => (typeof v === "string" ? v : "");

export function BusinessSettingsView() {
  const branches = useBranches();
  const company = useCompany();
  const issuer = useIssuer();
  const { can } = useSession();
  const [editing, setEditing] = useState<Branch | "new" | null>(null);
  const [editingCompany, setEditingCompany] = useState(false);
  const canManage = can("settings.manage");
  const hasCompany = !!company.data;
  const noHeadOffice = !(branches.data ?? []).some((b) => b.is_head_office);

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

  const c = company.data;
  const companyAddress = c ? [c.address_line1, c.address_line2, c.city, c.district].filter(Boolean).join(", ") : "";

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Settings" }, { label: "Business & Branches" }]}
        title="Business & Branches"
        description="The company name and the head-office branch address and phone are printed on GRNs and invoices."
      />
      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1fr_340px]">
        <div className="space-y-4">
          <Card>
            <CardHeader
              title="Company"
              description="The legal entity this ERP runs for"
              actions={
                canManage && company.data !== undefined ? (
                  <Button size="sm" variant={hasCompany ? "ghost" : "primary"} icon={hasCompany ? Pencil : Plus} onClick={() => setEditingCompany(true)}>
                    {hasCompany ? "Edit company" : "Set up company"}
                  </Button>
                ) : undefined
              }
            />
            <QueryGate query={company}>
              <CardBody>
                {c ? (
                  <DetailList
                    items={[
                      ["Code", <span key="code" className="font-mono text-[12px]">{c.code}</span>],
                      ["Legal name", c.legal_name],
                      ["Trading name", c.trading_name || "—"],
                      ["Business registration no.", c.business_registration_number || "—"],
                      ["Taxpayer ID", c.taxpayer_identification_number || "—"],
                      ["Address", companyAddress || "—"],
                      ["Phone", c.phone || "—"],
                      ["Email", c.email || "—"],
                      ["Base currency", c.base_currency_code],
                      ["Financial year starts", MONTHS[c.financial_year_start_month - 1] ?? "—"],
                    ]}
                  />
                ) : (
                  <Notice tone="warning" icon={Building2} title="Company not set up">
                    Branches belong to the company, so set up the company record before adding branches.
                    {!canManage && " Ask an administrator with the Manage settings permission to do this."}
                  </Notice>
                )}
              </CardBody>
            </QueryGate>
          </Card>
          <Card>
            <CardHeader
              title="Branches"
              actions={
                canManage ? (
                  <Button size="sm" variant="primary" icon={Plus} disabled={!hasCompany} title={hasCompany ? undefined : "Set up the company first"} onClick={() => setEditing("new")}>
                    Add branch
                  </Button>
                ) : undefined
              }
            />
            <QueryGate query={branches}>
              <DataTable rows={branches.data ?? []} columns={columns} rowKey={(b) => b.id} initialSort={{ key: "code", dir: "asc" }} caption="Branches" />
            </QueryGate>
          </Card>
        </div>
        <Card className="self-start">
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
              The name comes from the company&apos;s trading name (or legal name), and the address and phone from the head-office branch.
              {!hasCompany && ` Until the company is set up, ${COMPANY_NAME} from the web app configuration is used.`}
            </Notice>
          </CardBody>
        </Card>
      </div>
      {editing && (
        <BranchDialog
          key={editing === "new" ? "new" : editing.id}
          branch={editing === "new" ? null : editing}
          suggestHeadOffice={noHeadOffice}
          onClose={() => setEditing(null)}
        />
      )}
      {editingCompany && <CompanyDialog company={c ?? null} onClose={() => setEditingCompany(false)} />}
    </>
  );
}

function BranchDialog({ branch, suggestHeadOffice, onClose }: { branch: Branch | null; suggestHeadOffice: boolean; onClose: () => void }) {
  const toast = useToast();
  const creating = branch === null;
  const fields = BRANCH_FIELDS;
  const [v, setV] = useState<Record<BranchFields, string>>(() => {
    const out = {} as Record<BranchFields, string>;
    for (const [k] of BRANCH_FIELDS) out[k] = branch ? text(branch[k]) : "";
    return out;
  });
  const [headOffice, setHeadOffice] = useState(branch ? !!branch.is_head_office : suggestHeadOffice);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const save = async () => {
    const missing: Record<string, string> = {};
    if (!v.name.trim()) missing.name = "Enter the branch name.";
    if (Object.keys(missing).length > 0) {
      setErrors(missing);
      return;
    }
    setBusy(true);
    try {
      const body: Record<string, unknown> = Object.fromEntries(fields.map(([k]) => [k, v[k].trim() || null]));
      if (creating || headOffice !== !!branch?.is_head_office) body.is_head_office = headOffice;
      if (creating) await api.post(PATHS.branches, body);
      else await api.patch(`${PATHS.branches}/${branch.id}`, body);
      invalidate(PATHS.branches);
      toast.success(creating ? "Branch added" : "Branch saved", v.name);
      onClose();
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.fieldErrors);
      toast.error(creating ? "Branch not added" : "Branch not saved", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title={creating ? "Add branch" : `Edit ${branch.name}`}
      description={creating ? "A business location. Every transaction is recorded against a branch. The branch code (BR-001…) is assigned when you save." : `Branch ${branch.code}`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {creating ? "Add branch" : "Save branch"}
          </Button>
        </>
      }
    >
      <div className="@container">
        <div className="grid grid-cols-1 gap-x-4 gap-y-5 @md:grid-cols-2">
          {fields.map(([k, labelText, required]) => (
            <Field key={k} label={labelText} required={required} error={errors[k]} span={k.startsWith("address") ? "full" : undefined}>
              {(p) => <Input {...p} value={v[k]} onChange={(e) => setV({ ...v, [k]: e.target.value })} invalid={!!errors[k]} />}
            </Field>
          ))}
          <label className="flex items-center gap-2 text-[13px] @md:col-span-2">
            <input type="checkbox" checked={headOffice} onChange={(e) => setHeadOffice(e.target.checked)} className="size-4 accent-[var(--accent)]" />
            Head office (its address and phone are printed on documents)
          </label>
          {errors.is_head_office && <p className="text-[12px] text-danger @md:col-span-2">{errors.is_head_office}</p>}
        </div>
      </div>
    </Dialog>
  );
}

function CompanyDialog({ company, onClose }: { company: Company | null; onClose: () => void }) {
  const toast = useToast();
  const creating = company === null;
  const [v, setV] = useState<Record<CompanyFields, string>>(() => {
    const out = {} as Record<CompanyFields, string>;
    for (const [k] of COMPANY_FIELDS) out[k] = company ? text(company[k]) : "";
    if (creating) out.trading_name = COMPANY_NAME;
    return out;
  });
  const [fyStart, setFyStart] = useState(String(company?.financial_year_start_month ?? 4));
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const save = async () => {
    const missing: Record<string, string> = {};
    if (!v.legal_name.trim()) missing.legal_name = "Enter the registered legal name.";
    if (Object.keys(missing).length > 0) {
      setErrors(missing);
      return;
    }
    setBusy(true);
    try {
      const body = { ...Object.fromEntries(COMPANY_FIELDS.map(([k]) => [k, v[k].trim() || null])), financial_year_start_month: Number(fyStart) };
      if (creating) await api.post(PATHS.company, body);
      else await api.patch(PATHS.company, body);
      invalidate(PATHS.company);
      toast.success(creating ? "Company set up" : "Company saved", v.legal_name);
      onClose();
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.fieldErrors);
      toast.error("Company not saved", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title={creating ? "Set up company" : "Edit company"}
      description={creating ? "The single legal entity this ERP runs for. The company code (CMP-01) is assigned when you save." : `Company ${company.code}`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {creating ? "Create company" : "Save company"}
          </Button>
        </>
      }
    >
      <div className="@container">
        <div className="grid grid-cols-1 gap-x-4 gap-y-5 @md:grid-cols-2">
          {COMPANY_FIELDS.map(([k, labelText, required]) => (
            <Field key={k} label={labelText} required={required} error={errors[k]} span={k === "legal_name" || k.startsWith("address") ? "full" : undefined}>
              {(p) => <Input {...p} value={v[k]} onChange={(e) => setV({ ...v, [k]: e.target.value })} invalid={!!errors[k]} />}
            </Field>
          ))}
          <Field label="Financial year starts" error={errors.financial_year_start_month}>
            {(p) => (
              <Select {...p} value={fyStart} onChange={(e) => setFyStart(e.target.value)}>
                {MONTHS.map((m, i) => (
                  <option key={m} value={String(i + 1)}>
                    {m}
                  </option>
                ))}
              </Select>
            )}
          </Field>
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
