"use client";

import { Copy, KeyRound, Pencil, Plus, ShieldCheck, UserCog, Users, UserX, UserCheck } from "lucide-react";
import { useMemo, useState } from "react";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field, FormSection, Input, SearchInput, Select, Toggle } from "@/components/ui/form";
import { ConfirmDialog, Dialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useBranches, useList } from "@/lib/api/resources";
import type { User } from "@/lib/api/types";
import { dateTime, int } from "@/lib/format";
import { useSession } from "@/lib/session";
import { SUPER_ADMIN, useRoles, type Role } from "./roles-view";

const USERS = "users";
export const useUsers = () => useList<User>(USERS);

const STATUS_LABEL: Record<string, string> = { active: "Active", suspended: "Suspended", disabled: "Disabled" };

/** A random temporary password that meets the backend rule (10+ chars, upper, lower, digit). */
function temporaryPassword(): string {
  const upper = "ABCDEFGHJKLMNPQRSTUVWXYZ";
  const lower = "abcdefghijkmnpqrstuvwxyz";
  const digits = "23456789";
  const all = upper + lower + digits;
  const pick = (set: string) => set[crypto.getRandomValues(new Uint32Array(1))[0] % set.length];
  const chars = [pick(upper), pick(lower), pick(digits), ...Array.from({ length: 9 }, () => pick(all))];
  for (let i = chars.length - 1; i > 0; i--) {
    const j = crypto.getRandomValues(new Uint32Array(1))[0] % (i + 1);
    [chars[i], chars[j]] = [chars[j], chars[i]];
  }
  return chars.join("");
}

/** Users: create logins, edit details, assign roles, reset passwords and suspend accounts. */
export function UsersView() {
  const users = useUsers();
  const { can, user: me, isSuperAdministrator } = useSession();
  // Role names need roles.view; without it the codes are shown.
  const roles = useRoles(can("roles.view"));
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [role, setRole] = useState("");
  const [viewId, setViewId] = useState<string | null>(null);
  const [form, setForm] = useState<{ user: User | null } | null>(null);
  const [rolesFor, setRolesFor] = useState<User | null>(null);
  const [resetFor, setResetFor] = useState<User | null>(null);
  const [statusChange, setStatusChange] = useState<{ user: User; to: string } | null>(null);

  const all = useMemo(() => users.data ?? [], [users.data]);
  const roleName = useMemo(() => new Map((roles.data ?? []).map((r) => [r.code, r.name])), [roles.data]);
  const term = q.trim().toLowerCase();
  const rows = all.filter(
    (u) =>
      (!status || u.status === status) &&
      (!role || (u.roles ?? []).includes(role)) &&
      (!term || [u.name, u.username, u.email, u.phone].filter(Boolean).join(" ").toLowerCase().includes(term)),
  );
  const viewing = viewId ? all.find((u) => u.id === viewId) : undefined;

  /** Only super administrators may change a super administrator (the backend enforces this too). */
  const protectedUser = (u: User) => (u.roles ?? []).includes(SUPER_ADMIN) && !isSuperAdministrator;
  const canManage = can("users.manage");
  const canRoles = can("roles.manage");

  const columns: Column<User>[] = [
    {
      key: "name",
      header: "User",
      sortValue: (u) => u.name,
      cell: (u) => (
        <div className="min-w-0">
          <div className="font-medium text-fg">
            {u.name}
            {u.id === me?.id && <span className="ml-1.5 text-[12px] font-normal text-fg-subtle">(you)</span>}
          </div>
          <div className="font-mono text-[12px] text-fg-muted">{u.username}</div>
        </div>
      ),
    },
    {
      key: "roles",
      header: "Roles",
      cell: (u) =>
        (u.roles ?? []).length === 0 ? (
          <span className="text-fg-subtle">No role</span>
        ) : (
          <div className="flex flex-wrap gap-1">
            {(u.roles ?? []).map((r) => (
              <Badge key={r} tone={r === SUPER_ADMIN ? "accent" : "neutral"}>
                {roleName.get(r) ?? r}
              </Badge>
            ))}
          </div>
        ),
    },
    { key: "contact", header: "Email / phone", hideBelow: "lg", cell: (u) => <span className="text-fg-muted">{[u.email, u.phone].filter(Boolean).join(" · ") || "—"}</span> },
    { key: "login", header: "Last sign-in", hideBelow: "md", sortValue: (u) => u.last_login_at ?? "", cell: (u) => (u.last_login_at ? dateTime(u.last_login_at) : <span className="text-fg-subtle">Never</span>) },
    {
      key: "status",
      header: "Status",
      sortValue: (u) => u.status,
      cell: (u) => (
        <div className="flex flex-wrap gap-1">
          <StatusBadge status={u.status} />
          {u.must_change_password && <Badge tone="warning">Temporary password</Badge>}
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Settings" }, { label: "Users" }]}
        title="Users"
        description="Sign-in accounts for office staff and representatives. Roles decide what each user can see and do."
        actions={
          canManage ? (
            <Button variant="primary" icon={Plus} onClick={() => setForm({ user: null })}>
              Add user
            </Button>
          ) : undefined
        }
      />
      <QueryGate query={users}>
        <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
          <StatCard label="Users" value={int(all.length)} icon={Users} />
          <StatCard label="Active" value={int(all.filter((u) => u.status === "active").length)} icon={UserCheck} tone="success" />
          <StatCard label="Suspended or disabled" value={int(all.filter((u) => u.status !== "active").length)} icon={UserX} tone="warning" />
          <StatCard label="Awaiting password change" value={int(all.filter((u) => u.must_change_password).length)} icon={KeyRound} tone="info" />
        </div>
        <Card>
          <Toolbar right={<span className="tnum">{rows.length} of {all.length}</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search name, username, email or phone…" className="sm:w-80" label="Search users" />
            <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-36">
              <option value="">Any status</option>
              {Object.entries(STATUS_LABEL).map(([value, text]) => (
                <option key={value} value={value}>
                  {text}
                </option>
              ))}
            </Select>
            <Select aria-label="Filter by role" value={role} onChange={(e) => setRole(e.target.value)} className="sm:w-48">
              <option value="">Any role</option>
              {(roles.data ?? []).map((r) => (
                <option key={r.code} value={r.code}>
                  {r.name}
                </option>
              ))}
            </Select>
          </Toolbar>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(u) => u.id}
            onRowClick={(u) => setViewId(u.id)}
            initialSort={{ key: "name", dir: "asc" }}
            pageSize={25}
            caption="Users"
            empty={<EmptyState icon={Users} title="No users match" description="Try a different search or clear the filters." />}
          />
        </Card>
      </QueryGate>

      <Drawer
        open={!!viewing}
        onClose={() => setViewId(null)}
        title={viewing?.name ?? ""}
        subtitle={viewing?.username}
        badges={viewing ? <StatusBadge status={viewing.status} /> : undefined}
        footer={
          viewing && !protectedUser(viewing) && (canManage || canRoles) ? (
            <>
              {canManage && viewing.id !== me?.id && (
                <Button
                  className="mr-auto"
                  icon={viewing.status === "active" ? UserX : UserCheck}
                  onClick={() => setStatusChange({ user: viewing, to: viewing.status === "active" ? "suspended" : "active" })}
                >
                  {viewing.status === "active" ? "Suspend" : "Reactivate"}
                </Button>
              )}
              {canManage && (
                <Button icon={KeyRound} onClick={() => setResetFor(viewing)}>
                  Reset password
                </Button>
              )}
              {canRoles && (
                <Button icon={ShieldCheck} onClick={() => setRolesFor(viewing)}>
                  Roles
                </Button>
              )}
              {canManage && (
                <Button variant="primary" icon={Pencil} onClick={() => setForm({ user: viewing })}>
                  Edit
                </Button>
              )}
            </>
          ) : undefined
        }
      >
        {viewing && (
          <div className="space-y-5">
            {protectedUser(viewing) && (
              <Notice tone="info" title="Super administrator account">
                Only another super administrator can change this account.
              </Notice>
            )}
            <DetailList
              items={[
                ["Roles", (viewing.roles ?? []).map((r) => roleName.get(r) ?? r).join(", ") || "No role"],
                ["Email", viewing.email ?? "—"],
                ["Phone", viewing.phone ?? "—"],
                ["Default branch", viewing.default_branch ? `${viewing.default_branch.name} (${viewing.default_branch.code})` : "—"],
                ["Last sign-in", viewing.last_login_at ? dateTime(viewing.last_login_at) : "Never"],
                ["Password", viewing.must_change_password ? "Temporary: must be changed at next sign-in" : "Set by the user"],
                ["Created", viewing.created_at ? dateTime(viewing.created_at) : "—"],
              ]}
            />
          </div>
        )}
      </Drawer>

      {form && <UserFormDialog key={form.user?.id ?? "new"} user={form.user} roles={roles.data ?? []} onClose={() => setForm(null)} onCreated={(u) => setViewId(u.id)} />}
      {rolesFor && <UserRolesDialog key={rolesFor.id} user={rolesFor} roles={roles.data ?? []} isSelf={rolesFor.id === me?.id} onClose={() => setRolesFor(null)} />}
      {resetFor && <ResetPasswordDialog key={resetFor.id} user={resetFor} onClose={() => setResetFor(null)} />}
      <StatusDialog change={statusChange} onClose={() => setStatusChange(null)} />
    </>
  );
}

/** Roles the signed-in user may hand out: the super administrator role only by a super administrator. */
function assignableRoles(roles: Role[], isSuperAdministrator: boolean) {
  return roles.filter((r) => r.code !== SUPER_ADMIN || isSuperAdministrator);
}

function RolePicker({ roles, value, onChange }: { roles: Role[]; value: string[]; onChange: (codes: string[]) => void }) {
  const toggle = (code: string) => onChange(value.includes(code) ? value.filter((c) => c !== code) : [...value, code]);
  return (
    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
      {roles.map((r) => (
        <label
          key={r.code}
          className="flex cursor-pointer items-start gap-2.5 rounded-lg border border-border p-2.5 text-[13px] hover:border-border-strong has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft"
        >
          <input type="checkbox" className="mt-0.5 accent-[var(--color-accent)]" checked={value.includes(r.code)} onChange={() => toggle(r.code)} />
          <span className="min-w-0">
            <span className="block font-medium text-fg">{r.name}</span>
            {r.description && <span className="block text-[12px] leading-4 text-fg-muted">{r.description}</span>}
          </span>
        </label>
      ))}
    </div>
  );
}

function UserFormDialog({ user, roles, onClose, onCreated }: { user: User | null; roles: Role[]; onClose: () => void; onCreated: (u: User) => void }) {
  const toast = useToast();
  const branches = useBranches();
  const { can, isSuperAdministrator } = useSession();
  const isNew = user === null;
  const [v, setV] = useState({
    name: user?.name ?? "",
    username: user?.username ?? "",
    email: user?.email ?? "",
    phone: user?.phone ?? "",
    default_branch_id: user?.default_branch?.id ?? "",
    branch_locked: user?.branch_locked ?? false,
  });
  const [password] = useState(() => (isNew ? temporaryPassword() : ""));
  const [roleCodes, setRoleCodes] = useState<string[]>([]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof v, value: string) => setV((prev) => ({ ...prev, [k]: value }));

  const save = async () => {
    const e: Record<string, string> = {};
    if (!v.name.trim()) e.name = "Enter the user's full name.";
    if (isNew && !/^[A-Za-z0-9_-]+$/.test(v.username.trim())) e.username = "Use letters, digits, dashes or underscores only.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    const body = {
      name: v.name.trim(),
      email: v.email.trim() || null,
      phone: v.phone.trim() || null,
      default_branch_id: v.default_branch_id || null,
      branch_locked: v.branch_locked,
    };
    try {
      if (isNew) {
        const res = await api.post<{ data: User }>(USERS, { ...body, username: v.username.trim(), password, ...(roleCodes.length ? { roles: roleCodes } : {}) });
        toast.success("User created", `Give ${res.data.username} the temporary password; they must change it at first sign-in.`);
        onCreated(res.data);
      } else {
        await api.patch(`${USERS}/${user.id}`, body);
        toast.success("User updated", v.name.trim());
      }
      invalidate(USERS);
      onClose();
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error(isNew ? "User not created" : "User not updated", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isNew ? "Add user" : "Edit user"}
      description={isNew ? "The user signs in with the username and the temporary password below, then sets their own password." : user.username}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {isNew ? "Create user" : "Save changes"}
          </Button>
        </>
      }
    >
      <div className="space-y-6">
        <FormSection title="Account" icon={UserCog}>
          <Field label="Full name" required error={errors.name}>
            {(p) => <Input {...p} value={v.name} maxLength={150} onChange={(e) => set("name", e.target.value)} />}
          </Field>
          <Field label="Username" required={isNew} error={errors.username} hint={isNew ? "Cannot be changed later." : undefined}>
            {(p) => <Input {...p} value={v.username} maxLength={60} disabled={!isNew} autoComplete="off" onChange={(e) => set("username", e.target.value)} />}
          </Field>
          <Field label="Email" error={errors.email}>
            {(p) => <Input {...p} type="email" value={v.email} maxLength={150} onChange={(e) => set("email", e.target.value)} />}
          </Field>
          <Field label="Phone" error={errors.phone}>
            {(p) => <Input {...p} value={v.phone} maxLength={30} onChange={(e) => set("phone", e.target.value)} />}
          </Field>
          <Field label="Default branch" error={errors.default_branch_id}>
            {(p) => (
              <Select {...p} value={v.default_branch_id} onChange={(e) => set("default_branch_id", e.target.value)}>
                <option value="">None</option>
                {(branches.data ?? []).map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name} ({b.code})
                  </option>
                ))}
              </Select>
            )}
          </Field>
          <div className="col-span-full">
            <Toggle
              checked={v.branch_locked}
              onChange={(c) => setV((prev) => ({ ...prev, branch_locked: c }))}
              label="Limit to this branch"
              description="The user sees and records only the default branch, and cannot manage users or settings."
            />
          </div>
          {isNew && (
            <Field label="Temporary password" error={errors.password} hint="Generated for you. Copy it now: it is not shown again.">
              {(p) => (
                <div className="flex gap-2">
                  <Input {...p} value={password} readOnly className="font-mono" />
                  <Button
                    icon={Copy}
                    aria-label="Copy temporary password"
                    onClick={() => void navigator.clipboard.writeText(password).then(() => toast.success("Copied", "Temporary password copied."))}
                  />
                </div>
              )}
            </Field>
          )}
        </FormSection>
        {isNew && can("roles.manage") && (
          <FormSection title="Roles" icon={ShieldCheck} columns={1} description="What the user can see and do. You can change this later.">
            <RolePicker roles={assignableRoles(roles, isSuperAdministrator)} value={roleCodes} onChange={setRoleCodes} />
            {errors.roles && <p className="text-[12px] text-danger">{errors.roles}</p>}
          </FormSection>
        )}
      </div>
    </Dialog>
  );
}

function UserRolesDialog({ user, roles, isSelf, onClose }: { user: User; roles: Role[]; isSelf: boolean; onClose: () => void }) {
  const toast = useToast();
  const { isSuperAdministrator, refresh } = useSession();
  const [codes, setCodes] = useState<string[]>(user.roles ?? []);
  const [busy, setBusy] = useState(false);
  // A super administrator role the editor cannot grant stays as it is.
  const options = assignableRoles(roles, isSuperAdministrator);

  const save = async () => {
    setBusy(true);
    try {
      await api.put(`${USERS}/${user.id}/roles`, { roles: codes });
      invalidate(USERS);
      invalidate(PATHS.reps);
      if (isSelf) await refresh();
      toast.success("Roles updated", user.name);
      onClose();
    } catch (err) {
      toast.error("Roles not updated", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title="Roles"
      description={`${user.name} (${user.username})`}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            Save roles
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {isSelf && (
          <Notice tone="warning" title="You are changing your own roles">
            Removing a role that lets you manage users or roles locks you out of this screen.
          </Notice>
        )}
        {codes.length === 0 && <Notice tone="info">With no role the user can sign in but sees almost nothing.</Notice>}
        <RolePicker roles={options} value={codes} onChange={setCodes} />
      </div>
    </Dialog>
  );
}

function ResetPasswordDialog({ user, onClose }: { user: User; onClose: () => void }) {
  const toast = useToast();
  const [password] = useState(temporaryPassword);
  const [done, setDone] = useState(false);
  const [busy, setBusy] = useState(false);

  const reset = async () => {
    setBusy(true);
    try {
      await api.post(`${USERS}/${user.id}/reset-password`, { temporary_password: password });
      invalidate(USERS);
      setDone(true);
    } catch (err) {
      toast.error("Password not reset", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="sm"
      title="Reset password"
      description={`${user.name} (${user.username})`}
      footer={
        done ? (
          <Button variant="primary" onClick={onClose}>
            Done
          </Button>
        ) : (
          <>
            <Button onClick={onClose}>Cancel</Button>
            <Button variant="danger" icon={KeyRound} loading={busy} onClick={() => void reset()}>
              Reset password
            </Button>
          </>
        )
      }
    >
      {done ? (
        <div className="space-y-3">
          <p className="text-[13px] text-fg-muted">Give the user this temporary password. They must change it when they next sign in. It is not shown again.</p>
          <div className="flex gap-2">
            <Input value={password} readOnly aria-label="Temporary password" className="font-mono" />
            <Button
              icon={Copy}
              aria-label="Copy temporary password"
              onClick={() => void navigator.clipboard.writeText(password).then(() => toast.success("Copied", "Temporary password copied."))}
            />
          </div>
        </div>
      ) : (
        <p className="text-[13px] text-fg-muted">
          A new temporary password is issued and the user is signed out everywhere, including the mobile app. Phones keep any unsent invoices until the user signs in again.
        </p>
      )}
    </Dialog>
  );
}

function StatusDialog({ change, onClose }: { change: { user: User; to: string } | null; onClose: () => void }) {
  const toast = useToast();
  const [busy, setBusy] = useState(false);
  const suspending = change?.to !== "active";

  const apply = async () => {
    if (!change) return;
    setBusy(true);
    try {
      await api.patch(`${USERS}/${change.user.id}`, { status: change.to });
      invalidate(USERS);
      toast.success(suspending ? "User suspended" : "User reactivated", change.user.name);
      onClose();
    } catch (err) {
      toast.error("Status not changed", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <ConfirmDialog
      open={change !== null}
      onCancel={onClose}
      onConfirm={() => void apply()}
      title={suspending ? "Suspend user?" : "Reactivate user?"}
      tone={suspending ? "danger" : "primary"}
      confirmLabel={busy ? "Working…" : suspending ? "Suspend" : "Reactivate"}
      message={
        suspending
          ? "The user is signed out everywhere and cannot sign in until reactivated. Their records stay in reports and history."
          : "The user can sign in again with their current password."
      }
    />
  );
}
