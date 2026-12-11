"use client";

import { Info, Pencil, Plus, Power, type LucideIcon } from "lucide-react";
import { useMemo, useState, type ReactNode } from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { SearchInput, Select } from "@/components/ui/form";
import { ConfirmDialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { useSession } from "@/lib/session";
import { MasterFormDialog, type MasterField, type MasterValues } from "./master-form";

/** Create, edit and activate/deactivate support for a master list. */
export interface MasterManage<T> {
  /** Permission that allows changes (super administrators always pass). */
  permission: string;
  /** API collection path, e.g. PATHS.warehouses. */
  path: string;
  /** Singular name, e.g. "Warehouse". */
  noun: string;
  fields: MasterField[];
  /** Form values for an existing record. */
  values: (r: T) => MasterValues;
  /** Current state for the activate/deactivate button; omit to hide it. */
  isActive?: (r: T) => boolean;
  /** Display name for toasts and confirmations. */
  nameOf: (r: T) => string;
}

/** Generic searchable master data list with a detail drawer; editable when `manage` is given and allowed. */
export function MasterList<T extends { id: string }>({
  title,
  description,
  icon,
  rows,
  columns,
  searchText,
  searchPlaceholder,
  detailTitle,
  detailSubtitle,
  detailBadges,
  detail,
  stats,
  initialSort,
  query,
  statusOf,
  manage,
}: {
  title: string;
  description: string;
  icon: LucideIcon;
  rows: T[];
  columns: Column<T>[];
  searchText: (r: T) => string;
  searchPlaceholder: string;
  detailTitle: (r: T) => ReactNode;
  detailSubtitle?: (r: T) => ReactNode;
  detailBadges?: (r: T) => ReactNode;
  detail: (r: T) => { items: [ReactNode, ReactNode][]; extra?: ReactNode };
  stats?: ReactNode;
  initialSort?: { key: string; dir: "asc" | "desc" };
  /** The list's query, for loading and error states. */
  query: { data: unknown; error: unknown; loading: boolean; refetch: () => Promise<void> };
  /** "active" / "inactive" for the status filter; omit when the record has no status. */
  statusOf?: (r: T) => string;
  manage?: MasterManage<T>;
}) {
  const { can } = useSession();
  const toast = useToast();
  const canManage = Boolean(manage && can(manage.permission));
  const [form, setForm] = useState<{ row: T | null } | null>(null);
  const [confirmStatus, setConfirmStatus] = useState(false);
  const [busy, setBusy] = useState(false);
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [viewId, setViewId] = useState<string | null>(null);
  const hasStatus = Boolean(statusOf);

  const filtered = useMemo(() => {
    const t = q.trim().toLowerCase();
    return rows.filter((r) => (!t || searchText(r).toLowerCase().includes(t)) && (!status || statusOf?.(r) === status));
  }, [rows, q, status, searchText, statusOf]);

  const viewing = viewId ? rows.find((r) => r.id === viewId) : undefined;
  const d = viewing ? detail(viewing) : null;
  const viewingActive = viewing && manage?.isActive ? manage.isActive(viewing) : false;

  const toggleStatus = async () => {
    if (!viewing || !manage) return;
    const action = viewingActive ? "deactivate" : "activate";
    setBusy(true);
    try {
      await api.post(`${manage.path}/${viewing.id}/${action}`);
      invalidate(manage.path);
      toast.success(`${manage.noun} ${action}d`, manage.nameOf(viewing));
    } catch (err) {
      toast.error("Status not changed", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirmStatus(false);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Master Data" }, { label: title }]}
        title={title}
        description={description}
        actions={
          canManage && manage ? (
            <Button variant="primary" icon={Plus} onClick={() => setForm({ row: null })}>
              Add {manage.noun.toLowerCase()}
            </Button>
          ) : undefined
        }
      />
      <QueryGate query={query}>
      {stats}
      <Card>
        <Toolbar right={<span className="tnum">{filtered.length} of {rows.length}</span>}>
          <SearchInput value={q} onChange={setQ} placeholder={searchPlaceholder} className="sm:w-72" label={`Search ${title.toLowerCase()}`} />
          {hasStatus && (
            <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
              <option value="">Any status</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </Select>
          )}
        </Toolbar>
        <DataTable
          rows={filtered}
          columns={columns}
          rowKey={(r) => r.id}
          onRowClick={(r) => setViewId(r.id)}
          initialSort={initialSort}
          caption={title}
          empty={<EmptyState icon={icon} title="No records match" description="Try a different search or clear the status filter." />}
        />
      </Card>
      {!canManage && (
        <Notice tone="info" icon={Info} className="mt-3">
          Read-only view of the ERP records. You do not have permission to change this list; ask an administrator.
        </Notice>
      )}
      </QueryGate>

      <Drawer
        open={!!viewing}
        onClose={() => setViewId(null)}
        title={viewing ? detailTitle(viewing) : ""}
        subtitle={viewing && detailSubtitle ? detailSubtitle(viewing) : undefined}
        badges={viewing && detailBadges ? detailBadges(viewing) : undefined}
        footer={
          viewing && canManage && manage ? (
            <>
              {manage.isActive && (
                <Button icon={Power} className="mr-auto" onClick={() => setConfirmStatus(true)}>
                  {viewingActive ? "Deactivate" : "Activate"}
                </Button>
              )}
              <Button variant="primary" icon={Pencil} onClick={() => setForm({ row: viewing })}>
                Edit
              </Button>
            </>
          ) : undefined
        }
      >
        {d && (
          <div className="space-y-6">
            <DetailList items={d.items} />
            {d.extra}
          </div>
        )}
      </Drawer>

      {form && manage && (
        <MasterFormDialog
          key={form.row?.id ?? "new"}
          noun={manage.noun}
          path={manage.path}
          fields={manage.fields}
          initial={form.row ? manage.values(form.row) : {}}
          editId={form.row?.id}
          onClose={() => setForm(null)}
        />
      )}

      {manage?.isActive && (
        <ConfirmDialog
          open={confirmStatus && !!viewing}
          onCancel={() => setConfirmStatus(false)}
          onConfirm={() => void toggleStatus()}
          title={`${viewingActive ? "Deactivate" : "Activate"} ${manage.noun.toLowerCase()}?`}
          confirmLabel={busy ? "Working…" : viewingActive ? "Deactivate" : "Activate"}
          message={
            viewingActive
              ? "Inactive records stay in reports and history but cannot be picked on new documents."
              : "The record will be available again on new documents."
          }
        />
      )}
    </>
  );
}
