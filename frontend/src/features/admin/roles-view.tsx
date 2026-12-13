"use client";

import { Lock, Pencil, Plus, ShieldCheck } from "lucide-react";
import { useMemo, useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field, FormSection, Input, SearchInput, Select, Textarea } from "@/components/ui/form";
import { Dialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { int, label } from "@/lib/format";
import { useSession } from "@/lib/session";

export const SUPER_ADMIN = "super_administrator";
const ROLES = "roles";
const PERMISSIONS = "permissions";

export interface Role {
  code: string;
  name: string;
  description: string | null;
  is_system: boolean;
  permissions?: string[];
  users_count?: number;
}

export interface Permission {
  code: string;
  module: string;
  action: string;
  description: string | null;
}

/** All roles with their permission codes (the list is small, so no paging). */
export function useRoles(enabled = true) {
  return useQuery<Role[]>(enabled ? `${ROLES}:all` : null, async () => (await api.get<{ data: Role[] }>(ROLES)).data);
}

/** Every permission, grouped by module. */
function usePermissions() {
  return useQuery<Record<string, Permission[]>>(`${PERMISSIONS}:all`, async () => (await api.get<{ data: Record<string, Permission[]> }>(PERMISSIONS)).data);
}

/** Roles: named sets of permissions that are given to users. */
export function RolesView() {
  const roles = useRoles();
  const permissions = usePermissions();
  const { can } = useSession();
  const canManage = can("roles.manage");
  const [q, setQ] = useState("");
  const [viewCode, setViewCode] = useState<string | null>(null);
  const [form, setForm] = useState<{ role: Role | null } | null>(null);

  const all = useMemo(() => roles.data ?? [], [roles.data]);
  const total = useMemo(() => Object.values(permissions.data ?? {}).reduce((n, list) => n + list.length, 0), [permissions.data]);
  const term = q.trim().toLowerCase();
  const rows = all.filter((r) => !term || `${r.code} ${r.name} ${r.description ?? ""}`.toLowerCase().includes(term));
  const viewing = viewCode ? all.find((r) => r.code === viewCode) : undefined;

  const columns: Column<Role>[] = [
    {
      key: "name",
      header: "Role",
      sortValue: (r) => r.name,
      cell: (r) => (
        <div className="min-w-0">
          <div className="font-medium text-fg">{r.name}</div>
          <div className="font-mono text-[12px] text-fg-muted">{r.code}</div>
        </div>
      ),
    },
    { key: "description", header: "Description", hideBelow: "md", cell: (r) => <span className="line-clamp-2 text-fg-muted">{r.description ?? "—"}</span> },
    {
      key: "permissions",
      header: "Permissions",
      align: "right",
      sortValue: (r) => (r.code === SUPER_ADMIN ? total : r.permissions?.length ?? 0),
      cell: (r) => (r.code === SUPER_ADMIN ? <Badge tone="accent">All</Badge> : <span className="tnum">{int(r.permissions?.length ?? 0)}</span>),
    },
    { key: "users", header: "Users", align: "right", sortValue: (r) => r.users_count ?? 0, cell: (r) => <span className="tnum">{int(r.users_count ?? 0)}</span> },
    { key: "type", header: "Type", hideBelow: "sm", cell: (r) => (r.is_system ? <Badge>Built-in</Badge> : <Badge tone="info">Custom</Badge>) },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Settings" }, { label: "Roles & Permissions" }]}
        title="Roles & Permissions"
        description="A role is a named set of permissions. Changes apply to every user holding the role at their next request."
        actions={
          canManage ? (
            <Button variant="primary" icon={Plus} onClick={() => setForm({ role: null })}>
              Add role
            </Button>
          ) : undefined
        }
      />
      <QueryGate query={roles}>
        <Card>
          <Toolbar right={<span className="tnum">{rows.length} of {all.length}</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search roles…" className="sm:w-72" label="Search roles" />
          </Toolbar>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.code}
            onRowClick={(r) => setViewCode(r.code)}
            initialSort={{ key: "name", dir: "asc" }}
            pageSize={50}
            caption="Roles"
            empty={<EmptyState icon={ShieldCheck} title="No roles match" description="Try a different search." />}
          />
        </Card>
      </QueryGate>

      <Drawer
        open={!!viewing}
        onClose={() => setViewCode(null)}
        title={viewing?.name ?? ""}
        subtitle={viewing?.code}
        badges={viewing ? viewing.is_system ? <Badge>Built-in</Badge> : <Badge tone="info">Custom</Badge> : undefined}
        footer={
          viewing && canManage && viewing.code !== SUPER_ADMIN ? (
            <Button variant="primary" icon={Pencil} onClick={() => setForm({ role: viewing })}>
              Edit role
            </Button>
          ) : undefined
        }
      >
        {viewing && (
          <div className="space-y-5">
            <DetailList
              items={[
                ["Description", viewing.description ?? "—"],
                ["Users with this role", int(viewing.users_count ?? 0)],
              ]}
            />
            {viewing.code === SUPER_ADMIN ? (
              <Notice tone="info" icon={Lock} title="Every permission">
                Super administrators pass every permission check. This role cannot be edited.
              </Notice>
            ) : (
              <QueryGate query={permissions} rows={4}>
                <PermissionMatrix groups={permissions.data ?? {}} value={viewing.permissions ?? []} />
              </QueryGate>
            )}
          </div>
        )}
      </Drawer>

      {form && (
        <QueryGate query={permissions}>
          <RoleFormDialog key={form.role?.code ?? "new"} role={form.role} groups={permissions.data ?? {}} existing={all} onClose={() => setForm(null)} onSaved={setViewCode} />
        </QueryGate>
      )}
    </>
  );
}

/** Permissions grouped by module; read-only without onChange. */
function PermissionMatrix({ groups, value, onChange }: { groups: Record<string, Permission[]>; value: string[]; onChange?: (codes: string[]) => void }) {
  const selected = new Set(value);
  const modules = Object.keys(groups).sort();
  const set = (codes: string[], on: boolean) => {
    if (!onChange) return;
    const next = new Set(selected);
    for (const c of codes) {
      if (on) next.add(c);
      else next.delete(c);
    }
    onChange([...next].sort());
  };

  return (
    <div className="space-y-4">
      {modules.map((module) => {
        const list = groups[module];
        const codes = list.map((p) => p.code);
        const held = codes.filter((c) => selected.has(c)).length;
        if (!onChange && held === 0) return null;
        return (
          <fieldset key={module} className="rounded-lg border border-border">
            <legend className="sr-only">{label(module)}</legend>
            <div className="flex items-center justify-between gap-3 border-b border-border bg-surface-2/70 px-3 py-2">
              <span className="text-[13px] font-semibold text-fg">{label(module)}</span>
              <span className="flex items-center gap-2 text-[12px] text-fg-muted">
                <span className="tnum">
                  {held} of {codes.length}
                </span>
                {onChange && (
                  <Button size="sm" variant="ghost" onClick={() => set(codes, held < codes.length)}>
                    {held < codes.length ? "Select all" : "Clear"}
                  </Button>
                )}
              </span>
            </div>
            <ul className="divide-y divide-border">
              {list
                .filter((p) => onChange || selected.has(p.code))
                .map((p) => (
                  <li key={p.code}>
                    <label className={`flex items-start gap-2.5 px-3 py-2 text-[13px] ${onChange ? "cursor-pointer hover:bg-surface-2/60" : ""}`}>
                      {onChange && (
                        <input type="checkbox" className="mt-0.5 accent-[var(--color-accent)]" checked={selected.has(p.code)} onChange={(e) => set([p.code], e.target.checked)} />
                      )}
                      <span className="min-w-0">
                        <span className="block text-fg">{p.description ?? p.code}</span>
                        <span className="block font-mono text-[11px] text-fg-subtle">{p.code}</span>
                      </span>
                    </label>
                  </li>
                ))}
            </ul>
          </fieldset>
        );
      })}
    </div>
  );
}

function RoleFormDialog({
  role,
  groups,
  existing,
  onClose,
  onSaved,
}: {
  role: Role | null;
  groups: Record<string, Permission[]>;
  existing: Role[];
  onClose: () => void;
  onSaved: (code: string) => void;
}) {
  const toast = useToast();
  const { refresh } = useSession();
  const isNew = role === null;
  const [code, setCode] = useState(role?.code ?? "");
  const [name, setName] = useState(role?.name ?? "");
  const [description, setDescription] = useState(role?.description ?? "");
  const [codes, setCodes] = useState<string[]>(role?.permissions ?? []);
  const [copyFrom, setCopyFrom] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const save = async () => {
    const e: Record<string, string> = {};
    if (!name.trim()) e.name = "Enter a name for the role.";
    if (isNew && !/^[a-z][a-z0-9_]*$/.test(code.trim())) e.code = "Lower-case letters, digits and underscores, starting with a letter.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      const body = { name: name.trim(), description: description.trim() || null, permissions: codes };
      if (isNew) await api.post(ROLES, { code: code.trim(), ...body });
      else await api.patch(`${ROLES}/${role.code}`, body);
      invalidate(ROLES);
      // The signed-in user may hold this role; reload their permissions.
      await refresh();
      toast.success(isNew ? "Role created" : "Role updated", name.trim());
      onSaved(isNew ? code.trim() : role.code);
      onClose();
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error(isNew ? "Role not created" : "Role not updated", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="xl"
      title={isNew ? "Add role" : `Edit ${role.name}`}
      description={isNew ? "Choose the permissions the role grants." : `Changes apply to ${int(role.users_count ?? 0)} user(s) at once.`}
      footer={
        <>
          <span className="mr-auto text-[13px] text-fg-muted tnum">{codes.length} permissions selected</span>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {isNew ? "Create role" : "Save role"}
          </Button>
        </>
      }
    >
      <div className="space-y-6">
        <FormSection title="Role" icon={ShieldCheck}>
          <Field label="Name" required error={errors.name}>
            {(p) => <Input {...p} value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />}
          </Field>
          <Field label="Code" required={isNew} error={errors.code} hint={isNew ? "Used by the system; cannot be changed later." : undefined}>
            {(p) => <Input {...p} value={code} maxLength={60} disabled={!isNew} className="font-mono" onChange={(e) => setCode(e.target.value)} />}
          </Field>
          <Field label="Description" error={errors.description} span={2}>
            {(p) => <Textarea {...p} value={description} maxLength={500} onChange={(e) => setDescription(e.target.value)} />}
          </Field>
          {isNew && (
            <Field label="Start from" hint="Copies the permissions of an existing role; adjust them below." span={2}>
              {(p) => (
                <Select
                  {...p}
                  value={copyFrom}
                  onChange={(e) => {
                    setCopyFrom(e.target.value);
                    const source = existing.find((r) => r.code === e.target.value);
                    setCodes(source?.permissions ?? []);
                  }}
                >
                  <option value="">No permissions</option>
                  {existing
                    .filter((r) => r.code !== SUPER_ADMIN)
                    .map((r) => (
                      <option key={r.code} value={r.code}>
                        {r.name}
                      </option>
                    ))}
                </Select>
              )}
            </Field>
          )}
        </FormSection>
        <FormSection title="Permissions" columns={1}>
          <PermissionMatrix groups={groups} value={codes} onChange={setCodes} />
        </FormSection>
      </div>
    </Dialog>
  );
}
