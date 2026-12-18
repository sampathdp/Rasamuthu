"use client";

import { CheckCircle2, Plus, Receipt, Undo2, XCircle } from "lucide-react";
import { useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, Field, Input, SearchInput, Select, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { Expense, ExpenseOptions } from "@/lib/api/types";
import { amount, date, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

const STATUSES = ["", "submitted", "approved", "posted", "rejected", "reversed"] as const;

function refreshAll() {
  invalidate(PATHS.expenses, "accounting/reports", "accounting/cash-bank-accounts");
}

export function ExpensesView() {
  const { can } = useSession();
  const toast = useToast();
  const [status, setStatus] = useState<(typeof STATUSES)[number]>("");
  const [search, setSearch] = useState("");
  const [creating, setCreating] = useState(false);
  const [open, setOpen] = useState<Expense | null>(null);

  const list = useQuery<Expense[]>(`${PATHS.expenses}:list:${status}`, () => fetchAll<Expense>(PATHS.expenses, status ? { status } : undefined, 100, 5));
  const rows = (list.data ?? []).filter((e) => {
    const q = search.trim().toLowerCase();
    return !q || [e.expense_number, e.payee_name, e.description, e.reference, e.category?.name].some((v) => v?.toLowerCase().includes(q));
  });
  const waiting = (list.data ?? []).filter((e) => e.status === "submitted");
  const toPost = (list.data ?? []).filter((e) => e.status === "approved");

  const columns: Column<Expense>[] = [
    { key: "no", header: "Number", sortValue: (e) => e.expense_number, cell: (e) => <span className="font-mono text-[12px]">{e.expense_number}</span> },
    { key: "date", header: "Date", sortValue: (e) => e.expense_date, cell: (e) => <span className="tnum">{date(e.expense_date)}</span> },
    { key: "cat", header: "Category", hideBelow: "md", sortValue: (e) => e.category?.name ?? "", cell: (e) => e.category?.name ?? "—" },
    { key: "what", header: "Payee / description", hideBelow: "lg", cell: (e) => e.payee_name ?? e.description ?? "—" },
    { key: "total", header: "Total", align: "right", sortValue: (e) => num(e.total_amount), cell: (e) => <span className="font-medium">{amount(num(e.total_amount))}</span> },
    { key: "status", header: "Status", sortValue: (e) => e.status, cell: (e) => <StatusBadge status={e.status} /> },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Expenses" }]}
        title="Expenses"
        description="Record an expense, have someone else approve it, then post it to the ledger."
        actions={can("expenses.create") ? <Button variant="primary" icon={Plus} onClick={() => setCreating(true)}>New expense</Button> : undefined}
      />
      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Waiting for approval" value={String(waiting.length)} note={amount(waiting.reduce((a, e) => a + num(e.total_amount), 0))} tone="warning" />
        <StatCard label="Approved, not posted" value={String(toPost.length)} note={amount(toPost.reduce((a, e) => a + num(e.total_amount), 0))} tone="info" />
        <StatCard label="Shown" value={String(rows.length)} note={amount(rows.reduce((a, e) => a + num(e.total_amount), 0))} tone="accent" />
      </div>
      <Card>
        <Toolbar>
          <SearchInput value={search} onChange={setSearch} placeholder="Search number, payee, description…" />
          <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value as (typeof STATUSES)[number])} className="sm:w-44">
            {STATUSES.map((s) => (
              <option key={s} value={s}>
                {s ? s[0].toUpperCase() + s.slice(1) : "All statuses"}
              </option>
            ))}
          </Select>
        </Toolbar>
        <QueryGate query={list}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(e) => e.id}
            onRowClick={setOpen}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Expenses"
            empty={<EmptyState icon={Receipt} title="No expenses" description="Recorded expenses appear here." />}
          />
        </QueryGate>
      </Card>

      {creating && (
        <NewExpenseDialog
          onClose={() => setCreating(false)}
          onDone={(e) => {
            setCreating(false);
            refreshAll();
            toast.success("Expense recorded", e.expense_number);
          }}
        />
      )}
      {open && <ExpenseDrawer key={open.id} expense={open} onClose={() => setOpen(null)} onChanged={() => { refreshAll(); setOpen(null); }} />}
    </>
  );
}

function ExpenseDrawer({ expense: e, onClose, onChanged }: { expense: Expense; onClose: () => void; onChanged: () => void }) {
  const { can } = useSession();
  const toast = useToast();
  const [busy, setBusy] = useState(false);
  const [ask, setAsk] = useState<"reject" | "reverse" | null>(null);

  const act = async (action: "approve" | "post" | "reject" | "reverse", body?: { reason: string }) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.expenses}/${e.id}/${action}`, body);
      toast.success({ approve: "Approved", post: "Posted to the ledger", reject: "Rejected", reverse: "Reversed" }[action]);
      onChanged();
    } catch (err) {
      toast.error("Could not do that", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const canCheck = e.status === "submitted" && can("expenses.approve");
  return (
    <>
      <Dialog
        open
        onClose={onClose}
        title={e.expense_number}
        description={`${e.category?.name ?? "Expense"} · ${date(e.expense_date)}`}
        footer={
          <>
            <Button variant="ghost" onClick={onClose} disabled={busy}>
              Close
            </Button>
            {canCheck && !e.created_by_me && (
              <>
                <Button icon={XCircle} disabled={busy} onClick={() => setAsk("reject")}>
                  Reject
                </Button>
                <Button variant="primary" icon={CheckCircle2} loading={busy} onClick={() => act("approve")}>
                  Approve
                </Button>
              </>
            )}
            {e.status === "approved" && can("expenses.post") && (
              <Button variant="primary" loading={busy} onClick={() => act("post")}>
                Post to ledger
              </Button>
            )}
            {e.status === "posted" && can("expenses.post") && (
              <Button icon={Undo2} disabled={busy} onClick={() => setAsk("reverse")}>
                Reverse
              </Button>
            )}
          </>
        }
      >
        <div className="space-y-3">
          {canCheck && e.created_by_me && <Notice tone="info">You recorded this expense, so someone else must approve it.</Notice>}
          {e.status === "rejected" && <Notice tone="warning">Rejected: {e.rejection_reason}</Notice>}
          {e.status === "reversed" && <Notice tone="warning">Reversed: {e.reversal_reason}</Notice>}
          <DetailList
            items={[
              ["Status", <StatusBadge key="s" status={e.status} />],
              ["Branch", e.branch?.name ?? "—"],
              ["Payee", e.payee_name ?? "—"],
              ["Paid from", e.paid_from_account?.name ?? (e.supplier ? `Owed to ${e.supplier.name}` : "—")],
              ["Reference", e.reference ?? "—"],
              ["Amount", amount(num(e.net_amount))],
              ["Tax", amount(num(e.tax_amount))],
              ["Total", amount(num(e.total_amount))],
              ["Description", e.description ?? "—"],
            ]}
          />
        </div>
      </Dialog>
      <CancelDialog
        open={ask !== null}
        title={ask === "reject" ? "Reject expense" : "Reverse expense"}
        message={ask === "reject" ? "Say why, so the person who recorded it knows." : "The ledger gets the mirror entry."}
        busy={busy}
        confirmLabel={ask === "reject" ? "Reject" : "Reverse"}
        onCancel={() => setAsk(null)}
        onConfirm={(reason) => {
          const action = ask;
          setAsk(null);
          if (action) void act(action, { reason });
        }}
      />
    </>
  );
}

function NewExpenseDialog({ onClose, onDone }: { onClose: () => void; onDone: (e: Expense) => void }) {
  const toast = useToast();
  const today = useToday() ?? "";
  const options = useQuery<ExpenseOptions>(`${PATHS.expenses}:options`, async () => (await api.get<{ data: ExpenseOptions }>(`${PATHS.expenses}/options`)).data);
  const [f, setF] = useState({ branch: "", category: "", date: "", net: "", tax: "", payee: "", account: "", supplier: "", reference: "", description: "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const o = options.data;
  const set = (k: keyof typeof f) => (v: string) => setF((p) => ({ ...p, [k]: v }));
  const branch = f.branch || o?.branches[0]?.id || "";
  const total = num(f.net) + num(f.tax);

  const submit = async () => {
    const e: Record<string, string> = {};
    if (!branch) e.branch_id = "Choose the branch.";
    if (!f.category) e.expense_category_id = "Choose the category.";
    if (!(num(f.net) > 0)) e.net_amount = "Enter the amount.";
    if (!f.account && !f.supplier) e.paid_from_account_id = "Choose the paying account, or the supplier it is owed to.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      const res = await api.post<{ data: Expense }>(PATHS.expenses, {
        branch_id: branch,
        expense_category_id: Number(f.category),
        expense_date: f.date || today,
        net_amount: num(f.net).toFixed(2),
        tax_amount: f.tax.trim() ? num(f.tax).toFixed(2) : undefined,
        payee_name: f.payee.trim() || undefined,
        paid_from_account_id: f.account || undefined,
        supplier_id: !f.account && f.supplier ? f.supplier : undefined,
        reference: f.reference.trim() || undefined,
        description: f.description.trim() || undefined,
      });
      onDone(res.data);
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Could not record the expense", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="New expense"
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit}>
            Record
          </Button>
        </>
      }
    >
      <QueryGate query={options}>
        <div className="space-y-4">
          {(o?.branches.length ?? 0) > 1 && (
            <Field label="Branch" required error={errors.branch_id}>
              {(p) => (
                <Select {...p} value={branch} onChange={(e) => set("branch")(e.target.value)}>
                  {o?.branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
          )}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Category" required error={errors.expense_category_id}>
              {(p) => (
                <Select {...p} value={f.category} onChange={(e) => set("category")(e.target.value)}>
                  <option value="">Choose…</option>
                  {o?.categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            <Field label="Date" required error={errors.expense_date}>
              {(p) => <DateInput {...p} value={f.date || today} max={today || undefined} onChange={(e) => set("date")(e.target.value)} />}
            </Field>
            <Field label="Amount (LKR)" required error={errors.net_amount}>
              {(p) => <Input {...p} inputMode="decimal" className="tnum text-right" value={f.net} onChange={(e) => set("net")(e.target.value)} />}
            </Field>
            <Field label="Tax (LKR)" error={errors.tax_amount} hint={total > 0 ? `Total ${amount(total)}` : undefined}>
              {(p) => <Input {...p} inputMode="decimal" className="tnum text-right" value={f.tax} onChange={(e) => set("tax")(e.target.value)} />}
            </Field>
          </div>
          <Field label="Paid from" error={errors.paid_from_account_id}>
            {(p) => (
              <Select {...p} value={f.account} onChange={(e) => set("account")(e.target.value)}>
                <option value="">Not paid yet (owed to a supplier)</option>
                {(o?.paid_from_accounts ?? []).map((a) => (
                  <option key={a.id} value={a.id}>
                    {a.name} ({a.code})
                  </option>
                ))}
              </Select>
            )}
          </Field>
          {!f.account && (
            <Field label="Owed to supplier" error={errors.supplier_id}>
              {(p) => (
                <Select {...p} value={f.supplier} onChange={(e) => set("supplier")(e.target.value)}>
                  <option value="">Choose…</option>
                  {o?.suppliers.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
          )}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Payee">{(p) => <Input {...p} value={f.payee} maxLength={150} onChange={(e) => set("payee")(e.target.value)} />}</Field>
            <Field label="Reference">{(p) => <Input {...p} value={f.reference} maxLength={100} onChange={(e) => set("reference")(e.target.value)} />}</Field>
          </div>
          <Field label="Description">{(p) => <Textarea {...p} value={f.description} maxLength={1000} onChange={(e) => set("description")(e.target.value)} />}</Field>
        </div>
      </QueryGate>
    </Dialog>
  );
}
