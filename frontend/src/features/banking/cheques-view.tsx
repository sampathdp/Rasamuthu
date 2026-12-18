"use client";

import { Ban, CheckCircle2, FileCheck2, Landmark, Undo2, Wallet } from "lucide-react";
import { useMemo, useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, Field, Input, SearchInput, Select, Textarea } from "@/components/ui/form";
import { Dialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { Cheque } from "@/lib/api/types";
import { amount, date, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

const STATUS_LABEL: Record<string, string> = {
  in_hand: "In hand",
  deposited: "Deposited",
  cleared: "Cleared",
  returned: "Returned",
  issued: "Issued",
  cancelled: "Cancelled",
};

function invalidateAfterCheque() {
  invalidate(PATHS.cheques, "collections/receipts", "sales/invoices", "purchasing/payments", "purchasing/invoices", "purchasing/payables", "reports");
}

type Dir = "received" | "issued";

export function ChequesView() {
  const { can } = useSession();
  const toast = useToast();
  const today = useToday() ?? "";
  const manage = can("accounting.cheques.manage");

  const [direction, setDirection] = useState<Dir>("received");
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [picked, setPicked] = useState<Set<string>>(new Set());
  const [open, setOpen] = useState<Cheque | null>(null);
  const [depositing, setDepositing] = useState(false);

  const filters = { direction, status: status || undefined, date_from: from || undefined, date_to: to || undefined };
  const cheques = useQuery<Cheque[]>(`${PATHS.cheques}:list:${JSON.stringify(filters)}`, () => fetchAll<Cheque>(PATHS.cheques, filters, 100, 10));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (cheques.data ?? []).filter((c) => !t || [c.cheque_number, c.customer?.name ?? "", c.supplier?.name ?? "", c.drawer_name ?? "", c.deposit_number ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [cheques.data, q]);

  const sum = (list: Cheque[]) => list.reduce((a, c) => a + num(c.amount), 0);
  const all = cheques.data ?? [];
  const inHand = all.filter((c) => c.status === "in_hand");
  const postDated = inHand.filter((c) => !!today && c.cheque_date > today);
  const deposited = all.filter((c) => c.status === "deposited");
  const returned = all.filter((c) => c.status === "returned");
  const issuedOpen = all.filter((c) => c.status === "issued");

  const selectable = (c: Cheque) => manage && c.direction === "received" && c.status === "in_hand";
  const selected = rows.filter((c) => picked.has(c.id) && selectable(c));
  const toggle = (id: string) =>
    setPicked((s) => {
      const n = new Set(s);
      if (n.has(id)) n.delete(id);
      else n.add(id);
      return n;
    });

  const columns: Column<Cheque>[] = [
    ...(direction === "received" && manage
      ? ([
          {
            key: "pick",
            header: <span className="sr-only">Select</span>,
            width: "40px",
            cell: (c) =>
              selectable(c) ? (
                <input
                  type="checkbox"
                  aria-label={`Select cheque ${c.cheque_number}`}
                  checked={picked.has(c.id)}
                  onClick={(e) => e.stopPropagation()}
                  onChange={() => toggle(c.id)}
                />
              ) : null,
          },
        ] as Column<Cheque>[])
      : []),
    { key: "number", header: "Cheque no.", sortValue: (c) => c.cheque_number, cell: (c) => <span className="font-mono text-[12px] font-medium text-accent">{c.cheque_number}</span> },
    { key: "party", header: direction === "received" ? "Customer" : "Supplier", sortValue: (c) => (c.customer ?? c.supplier)?.name ?? "", cell: (c) => <span className="font-medium">{(c.customer ?? c.supplier)?.name ?? "—"}</span> },
    { key: "bank", header: "Bank", hideBelow: "lg", sortValue: (c) => c.bank?.name ?? "", cell: (c) => c.bank?.name ?? "—" },
    {
      key: "date",
      header: "Cheque date",
      sortValue: (c) => c.cheque_date,
      cell: (c) => (
        <span className="tnum">
          {date(c.cheque_date)}
          {c.status === "in_hand" && !!today && c.cheque_date > today && <span className="ml-1.5 text-[11px] text-warning">post-dated</span>}
        </span>
      ),
    },
    { key: "amount", header: "Amount (LKR)", align: "right", sortValue: (c) => num(c.amount), cell: (c) => <span className="font-medium">{amount(num(c.amount))}</span> },
    { key: "where", header: "Held / banked in", hideBelow: "md", sortValue: (c) => (c.deposited_to ?? c.held_in ?? c.issued_from)?.name ?? "", cell: (c) => (c.deposited_to ?? c.held_in ?? c.issued_from)?.name ?? "—" },
    { key: "status", header: "Status", sortValue: (c) => c.status, cell: (c) => <StatusBadge status={STATUS_LABEL[c.status] ?? c.status} /> },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Cheque Register" }]}
        title="Cheque Register"
        description="Track cheques received from customers and issued to suppliers, from receipt to clearing."
        actions={
          manage && direction === "received" ? (
            <Button variant="primary" icon={Landmark} disabled={selected.length === 0} onClick={() => setDepositing(true)}>
              Deposit selected{selected.length ? ` (${selected.length})` : ""}
            </Button>
          ) : undefined
        }
      />

      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {direction === "received" ? (
          <>
            <StatCard label="In hand" value={moneyShort(sum(inHand))} icon={Wallet} tone="info" note={`${inHand.length} cheque${inHand.length === 1 ? "" : "s"}`} />
            <StatCard label="Post-dated" value={moneyShort(sum(postDated))} icon={FileCheck2} tone="warning" note={`${postDated.length} not yet due`} />
            <StatCard label="Awaiting clearing" value={moneyShort(sum(deposited))} icon={Landmark} tone="accent" note={`${deposited.length} deposited`} />
            <StatCard label="Returned" value={moneyShort(sum(returned))} icon={Undo2} tone={returned.length ? "danger" : "success"} note={`${returned.length} bounced`} />
          </>
        ) : (
          <>
            <StatCard label="Issued, not cleared" value={moneyShort(sum(issuedOpen))} icon={FileCheck2} tone="info" note={`${issuedOpen.length} cheque${issuedOpen.length === 1 ? "" : "s"}`} />
          </>
        )}
      </div>

      <Card>
        <Toolbar right={<span className="tnum">{rows.length} cheques</span>}>
          <Select
            aria-label="Cheque direction"
            value={direction}
            onChange={(e) => {
              setDirection(e.target.value as Dir);
              setStatus("");
              setPicked(new Set());
            }}
            className="sm:w-40"
          >
            <option value="received">Received</option>
            <option value="issued">Issued</option>
          </Select>
          <SearchInput value={q} onChange={setQ} placeholder="Cheque no., party, deposit…" className="sm:w-60" label="Search cheques" />
          <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-36">
            <option value="">Any status</option>
            {(direction === "received" ? ["in_hand", "deposited", "cleared", "returned"] : ["issued", "cleared", "cancelled"]).map((s) => (
              <option key={s} value={s}>
                {STATUS_LABEL[s]}
              </option>
            ))}
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="Cheque date from" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="Cheque date to" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
        </Toolbar>
        <QueryGate query={cheques}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(c) => c.id}
            onRowClick={setOpen}
            initialSort={{ key: "date", dir: "asc" }}
            caption="Cheque register"
            empty={<EmptyState icon={FileCheck2} title="No cheques found" description="Cheques appear here when a receipt or supplier payment uses a cheque method." />}
          />
        </QueryGate>
      </Card>

      {depositing && (
        <DepositDialog
          cheques={selected}
          defaultDate={today}
          onClose={() => setDepositing(false)}
          onDone={() => {
            setDepositing(false);
            setPicked(new Set());
            invalidateAfterCheque();
            toast.success("Cheques deposited", "They stay uncleared until the bank confirms.");
          }}
        />
      )}
      {open && <ChequeDrawer cheque={open} manage={manage} today={today} onClose={() => setOpen(null)} />}
    </>
  );
}

/* ───────────────────────────── deposit ───────────────────────────── */

function DepositDialog({ cheques, defaultDate, onClose, onDone }: { cheques: Cheque[]; defaultDate: string; onClose: () => void; onDone: () => void }) {
  const accounts = useQuery<{ id: string; code: string; name: string }[]>(`${PATHS.cheques}:deposit-accounts`, async () => (await api.get<{ data: { id: string; code: string; name: string }[] }>(`${PATHS.cheques}/deposit-accounts`)).data);
  const [account, setAccount] = useState("");
  const [depositDate, setDepositDate] = useState("");
  const [slip, setSlip] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const total = cheques.reduce((a, c) => a + num(c.amount), 0);
  const custodies = new Set(cheques.map((c) => c.held_in?.id));
  const dateValue = depositDate || defaultDate;
  const futureDated = cheques.filter((c) => c.cheque_date > dateValue);

  const submit = async () => {
    if (!account) {
      setError("Choose the bank account.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      await api.post(`${PATHS.cheques}/deposit`, { cheque_ids: cheques.map((c) => c.id), bank_account_id: account, deposit_date: dateValue, slip_number: slip.trim() || null });
      onDone();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="Deposit cheques"
      description={`${cheques.length} cheque${cheques.length === 1 ? "" : "s"} totalling LKR ${amount(total)}.`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit} disabled={futureDated.length > 0 || custodies.size > 1}>
            Deposit
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {custodies.size > 1 && <Notice tone="warning">These cheques are held in different accounts. Deposit them in separate batches.</Notice>}
        {futureDated.length > 0 && <Notice tone="warning">{futureDated.length} cheque{futureDated.length === 1 ? " is" : "s are"} dated after the deposit date. Remove them or change the date.</Notice>}
        {error && <Notice tone="danger">{error}</Notice>}
        <Field label="Deposit into" required>
          {(p) => (
            <Select {...p} value={account} onChange={(e) => setAccount(e.target.value)}>
              <option value="">Choose a bank account…</option>
              {(accounts.data ?? []).map((a) => (
                <option key={a.id} value={a.id}>
                  {a.name} ({a.code})
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Deposit date" required>
          {(p) => <DateInput {...p} value={dateValue} onChange={(e) => setDepositDate(e.target.value)} />}
        </Field>
        <Field label="Slip number">{(p) => <Input {...p} value={slip} maxLength={60} onChange={(e) => setSlip(e.target.value)} />}</Field>
      </div>
    </Dialog>
  );
}

/* ───────────────────────────── detail ───────────────────────────── */

type Action = "clear" | "return" | "cancel" | null;

function ChequeDrawer({ cheque: initial, manage, today, onClose }: { cheque: Cheque; manage: boolean; today: string; onClose: () => void }) {
  const toast = useToast();
  const live = useQuery<Cheque>(`${PATHS.cheques}:${initial.id}`, async () => (await api.get<{ data: Cheque }>(`${PATHS.cheques}/${initial.id}`)).data);
  const c = live.data ?? initial;
  const [action, setAction] = useState<Action>(null);
  const [actionDate, setActionDate] = useState("");
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const dateValue = actionDate || today;

  const canClear = manage && ((c.direction === "received" && c.status === "deposited") || (c.direction === "issued" && c.status === "issued"));
  const canReturn = manage && c.direction === "received" && ["in_hand", "deposited", "cleared"].includes(c.status);
  const canCancel = manage && c.direction === "issued" && c.status === "issued";

  const run = async (path: string, body: Record<string, unknown>, done: string) => {
    setBusy(true);
    setError("");
    try {
      await api.post(`${PATHS.cheques}/${c.id}/${path}`, body);
      invalidateAfterCheque();
      toast.success(done, `Cheque ${c.cheque_number}`);
      setAction(null);
      setReason("");
      onClose();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const rows: [string, string | null | undefined][] = [
    [c.direction === "received" ? "Customer" : "Supplier", (c.customer ?? c.supplier)?.name],
    ["Bank", c.bank?.name],
    ["Drawer", c.drawer_name],
    ["Cheque date", date(c.cheque_date)],
    ["Received on", c.received_on ? date(c.received_on) : null],
    ["Held in", c.held_in?.name],
    ["Issued from", c.issued_from?.name],
    ["Deposited to", c.deposited_to?.name],
    ["Deposited on", c.deposited_on ? date(c.deposited_on) : null],
    ["Deposit no.", c.deposit_number],
    ["Slip no.", c.slip_number],
    ["Cleared on", c.cleared_on ? date(c.cleared_on) : null],
    ["Returned on", c.returned_on ? date(c.returned_on) : null],
    ["Reason", c.return_reason],
    ["Source", c.source ? c.source.number : null],
  ];

  return (
    <>
      <Drawer
        open
        onClose={onClose}
        title={`Cheque ${c.cheque_number}`}
        subtitle={`LKR ${amount(num(c.amount))}`}
        badges={<StatusBadge status={STATUS_LABEL[c.status] ?? c.status} />}
        footer={
          canClear || canReturn || canCancel ? (
            <div className="flex flex-wrap justify-end gap-2">
              {canReturn && (
                <Button variant="danger" icon={Undo2} onClick={() => setAction("return")}>
                  Mark returned
                </Button>
              )}
              {canCancel && (
                <Button variant="danger" icon={Ban} onClick={() => setAction("cancel")}>
                  Cancel cheque
                </Button>
              )}
              {canClear && (
                <Button variant="primary" icon={CheckCircle2} onClick={() => setAction("clear")}>
                  Mark cleared
                </Button>
              )}
            </div>
          ) : undefined
        }
      >
        <DetailList items={rows.filter(([, v]) => v).map(([k, v]) => [k, v as string])} />
      </Drawer>

      <Dialog
        open={action === "clear"}
        onClose={() => setAction(null)}
        title="Mark cheque cleared"
        description={c.direction === "received" ? "Use the date the bank credited the money." : "Use the date the bank paid the cheque."}
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setAction(null)} disabled={busy}>
              Back
            </Button>
            <Button variant="primary" loading={busy} onClick={() => run("clear", { cleared_on: dateValue }, "Cheque cleared")}>
              Mark cleared
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          {error && <Notice tone="danger">{error}</Notice>}
          <Field label="Cleared on" required>
            {(p) => <DateInput {...p} value={dateValue} onChange={(e) => setActionDate(e.target.value)} />}
          </Field>
        </div>
      </Dialog>

      <Dialog
        open={action === "return"}
        onClose={() => setAction(null)}
        title="Mark cheque returned"
        description="The customer owes the amount again and the linked invoices reopen."
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setAction(null)} disabled={busy}>
              Back
            </Button>
            <Button variant="danger" loading={busy} disabled={!reason.trim()} onClick={() => run("return", { returned_on: dateValue, reason: reason.trim() }, "Cheque returned")}>
              Mark returned
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          {error && <Notice tone="danger">{error}</Notice>}
          <Field label="Returned on" required>
            {(p) => <DateInput {...p} value={dateValue} onChange={(e) => setActionDate(e.target.value)} />}
          </Field>
          <Field label="Reason" required>
            {(p) => <Textarea {...p} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />}
          </Field>
        </div>
      </Dialog>

      <CancelDialog
        open={action === "cancel"}
        title="Cancel issued cheque"
        message="This reverses the supplier payment and reopens its invoices."
        busy={busy}
        confirmLabel="Cancel cheque"
        onCancel={() => setAction(null)}
        onConfirm={(r) => run("cancel", { reason: r }, "Cheque cancelled")}
      />
    </>
  );
}
