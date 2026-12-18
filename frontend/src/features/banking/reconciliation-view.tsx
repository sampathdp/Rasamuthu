"use client";

import { ArrowLeft, CheckCircle2, Eye, ListChecks, Plus, Receipt, Trash2, Undo2, Upload } from "lucide-react";
import { useMemo, useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DateInput, Field, Input, Select, Textarea } from "@/components/ui/form";
import { ConfirmDialog, Dialog } from "@/components/ui/overlay";
import { PageHeader, StatCard } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage, fetchAll } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { BankReconciliation, BankStatementLine, ReconciliationLine, ReconciliationOptions } from "@/lib/api/types";
import { amount, date, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { useToday } from "@/lib/use-today";
import { BankEntriesDialog, ImportStatementDialog, StatementCard } from "./statement-panel";

function invalidateReconciliation() {
  invalidate(PATHS.reconciliations, PATHS.deposits, "accounting/reports");
}

const SOURCE_LABEL: Record<string, string> = { bank_transaction: "Bank entry", manual: "Journal", customer_receipt: "Receipt", supplier_payment: "Supplier payment" };

export function ReconciliationView() {
  const [route, go] = useHashRoute();
  if (route[0] === "rec" && route[1]) return <Workspace key={route[1]} id={route[1]} onExit={() => go("")} />;
  return <ReconciliationList go={go} />;
}

/* ───────────────────────────── list ───────────────────────────── */

function ReconciliationList({ go }: { go: (h: string) => void }) {
  const { can } = useSession();
  const manage = can("accounting.reconciliation.manage");
  const options = useQuery<ReconciliationOptions>(`${PATHS.reconciliations}:options`, async () => (await api.get<{ data: ReconciliationOptions }>(`${PATHS.reconciliations}/options`)).data);
  const history = useQuery<BankReconciliation[]>(`${PATHS.reconciliations}:list`, () => fetchAll<BankReconciliation>(PATHS.reconciliations, undefined, 100, 5));
  const [starting, setStarting] = useState<string | null>(null);

  const columns: Column<BankReconciliation>[] = [
    { key: "date", header: "Statement date", sortValue: (r) => r.statement_date, cell: (r) => <span className="tnum font-medium">{date(r.statement_date)}</span> },
    { key: "bank", header: "Bank account", sortValue: (r) => r.bank_account?.name ?? "", cell: (r) => r.bank_account?.name ?? "—" },
    { key: "open", header: "Opening", align: "right", hideBelow: "md", sortValue: (r) => num(r.statement_opening_balance), cell: (r) => amount(num(r.statement_opening_balance)) },
    { key: "close", header: "Closing", align: "right", sortValue: (r) => num(r.statement_closing_balance), cell: (r) => <span className="font-medium">{amount(num(r.statement_closing_balance))}</span> },
    { key: "diff", header: "Difference", align: "right", hideBelow: "md", sortValue: (r) => num(r.difference), cell: (r) => <span className={num(r.difference) === 0 ? "" : "text-warning"}>{amount(num(r.difference))}</span> },
    { key: "ticked", header: "Lines", align: "right", hideBelow: "lg", sortValue: (r) => r.ticked_count, cell: (r) => r.ticked_count },
    { key: "status", header: "Status", sortValue: (r) => r.status, cell: (r) => <StatusBadge status={r.status === "draft" ? "In progress" : "Completed"} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (r) => (
        <Button
          size="sm"
          variant="ghost"
          icon={Eye}
          aria-label={`Open reconciliation ${r.statement_date}`}
          onClick={(e) => {
            e.stopPropagation();
            go(`rec/${r.id}`);
          }}
        >
          <span className="hidden xl:inline">Open</span>
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Bank Reconciliation" }]}
        title="Bank Reconciliation"
        description="Match the ledger of each bank account to its bank statement, line by line."
      />

      <QueryGate query={options}>
        <div className="mb-5 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
          {(options.data?.bank_accounts ?? []).map((b) => (
            <Card key={b.id}>
              <div className="flex items-start justify-between gap-3 p-4">
                <div className="min-w-0">
                  <div className="truncate font-medium">{b.name}</div>
                  <div className="text-[12px] text-fg-muted">{b.code}</div>
                  <div className="mt-2 text-[13px]">
                    {b.last_statement_date ? (
                      <>
                        Reconciled to <span className="tnum font-medium">{date(b.last_statement_date)}</span>
                        <span className="block text-fg-muted">Statement balance LKR {amount(num(b.last_statement_balance))}</span>
                      </>
                    ) : (
                      <span className="text-fg-muted">Never reconciled</span>
                    )}
                  </div>
                </div>
                {manage &&
                  (b.draft_id ? (
                    <Button size="sm" variant="primary" onClick={() => go(`rec/${b.draft_id}`)}>
                      Continue
                    </Button>
                  ) : (
                    <Button size="sm" variant="primary" icon={Plus} onClick={() => setStarting(b.id)}>
                      Reconcile
                    </Button>
                  ))}
              </div>
            </Card>
          ))}
          {(options.data?.bank_accounts.length ?? 0) === 0 && <EmptyState icon={ListChecks} title="No bank accounts" description="Add a bank account under Cash & Bank Accounts first." />}
        </div>
      </QueryGate>

      <Card>
        <QueryGate query={history}>
          <DataTable
            rows={history.data ?? []}
            columns={columns}
            rowKey={(r) => r.id}
            onRowClick={(r) => go(`rec/${r.id}`)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Bank reconciliations"
            empty={<EmptyState icon={ListChecks} title="No reconciliations yet" description="Start one from a bank account above when you have its statement." />}
          />
        </QueryGate>
      </Card>

      {starting && options.data && (
        <StartDialog
          options={options.data}
          initialBank={starting}
          onClose={() => setStarting(null)}
          onStarted={(r) => {
            setStarting(null);
            invalidateReconciliation();
            go(`rec/${r.id}`);
          }}
        />
      )}
    </>
  );
}

function StartDialog({ options, initialBank, onClose, onStarted }: { options: ReconciliationOptions; initialBank: string; onClose: () => void; onStarted: (r: BankReconciliation) => void }) {
  const toast = useToast();
  const today = useToday() ?? "";
  const [bankId, setBankId] = useState(initialBank);
  const [statementDate, setStatementDate] = useState("");
  const [closing, setClosing] = useState("");
  const [opening, setOpening] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const bank = options.bank_accounts.find((b) => b.id === bankId);
  const dateValue = statementDate || today;

  const submit = async () => {
    const e: Record<string, string> = {};
    if (!bankId) e.bank_account_id = "Choose the bank account.";
    if (closing.trim() === "" || Number.isNaN(Number(closing))) e.statement_closing_balance = "Enter the closing balance shown on the statement.";
    if (!bank?.last_statement_date && (opening.trim() === "" || Number.isNaN(Number(opening)))) e.statement_opening_balance = "Enter the opening balance shown on the statement.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      const res = await api.post<{ data: BankReconciliation }>(PATHS.reconciliations, {
        bank_account_id: bankId,
        statement_date: dateValue,
        statement_closing_balance: num(closing).toFixed(2),
        statement_opening_balance: bank?.last_statement_date ? undefined : num(opening).toFixed(2),
      });
      onStarted(res.data);
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Could not start the reconciliation", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="Start a reconciliation"
      description="Use the figures printed on the bank statement."
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit}>
            Start
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Bank account" required error={errors.bank_account_id}>
          {(p) => (
            <Select {...p} value={bankId} onChange={(e) => setBankId(e.target.value)}>
              <option value="">Choose…</option>
              {options.bank_accounts.map((b) => (
                <option key={b.id} value={b.id} disabled={!!b.draft_id}>
                  {b.name} ({b.code}){b.draft_id ? " — in progress" : ""}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Statement date" required error={errors.statement_date} hint={bank?.last_statement_date ? `Must be after ${date(bank.last_statement_date)}.` : undefined}>
          {(p) => <DateInput {...p} value={dateValue} max={today || undefined} onChange={(e) => setStatementDate(e.target.value)} />}
        </Field>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          {bank?.last_statement_date ? (
            <Field label="Opening balance" hint="Taken from the last reconciled statement.">
              {(p) => <Input {...p} value={amount(num(bank.last_statement_balance))} readOnly className="tnum text-right" />}
            </Field>
          ) : (
            <Field label="Opening balance" required error={errors.statement_opening_balance} hint="First reconciliation of this account.">
              {(p) => <Input {...p} inputMode="decimal" value={opening} className="tnum text-right" onChange={(e) => setOpening(e.target.value)} />}
            </Field>
          )}
          <Field label="Closing balance" required error={errors.statement_closing_balance}>
            {(p) => <Input {...p} inputMode="decimal" value={closing} className="tnum text-right" onChange={(e) => setClosing(e.target.value)} />}
          </Field>
        </div>
      </div>
    </Dialog>
  );
}

/* ───────────────────────────── workspace ───────────────────────────── */

const net = (l: ReconciliationLine) => num(l.debit) - num(l.credit);

function Workspace({ id, onExit }: { id: string; onExit: () => void }) {
  const toast = useToast();
  const { can } = useSession();
  const canManage = can("accounting.reconciliation.manage");
  const query = useQuery<BankReconciliation>(`${PATHS.reconciliations}:${id}`, async () => (await api.get<{ data: BankReconciliation }>(`${PATHS.reconciliations}/${id}`)).data);
  const rec = query.data;
  const editable = !!rec && rec.status === "draft" && canManage;

  /** Local ticks, valid only for the server state they were made against. */
  const [local, setLocal] = useState<{ key: string; set: Set<number> } | null>(null);
  const [busy, setBusy] = useState(false);
  const [dialog, setDialog] = useState<"charge" | "statement" | "reopen" | "discard" | "import" | "entries" | null>(null);
  const [seed, setSeed] = useState<BankStatementLine | null>(null);
  const [onlyOpen, setOnlyOpen] = useState(false);

  const lines = useMemo(() => rec?.lines ?? [], [rec?.lines]);
  const serverKey = rec ? `${rec.id}:${rec.ticked_count}:${rec.difference}:${rec.unmatched_statement_count ?? 0}:${rec.statement_closing_balance}:${lines.length}` : "";
  const serverTicked = useMemo(() => new Set(lines.filter((l) => l.ticked).map((l) => l.id)), [lines]);
  const ticked = local && local.key === serverKey ? local.set : serverTicked;
  const setTicked = (set: Set<number>) => setLocal({ key: serverKey, set });
  const tickedNet = lines.filter((l) => ticked.has(l.id)).reduce((a, l) => a + net(l), 0);
  const opening = num(rec?.statement_opening_balance);
  const closing = num(rec?.statement_closing_balance);
  const difference = Math.round((closing - opening - tickedNet) * 100) / 100;
  const outstanding = lines.filter((l) => !ticked.has(l.id)).reduce((a, l) => a + net(l), 0);
  const savedKey = useMemo(() => (rec?.lines ?? []).filter((l) => l.ticked).map((l) => l.id).sort((a, b) => a - b).join(","), [rec?.lines]);
  const dirty = [...ticked].sort((a, b) => a - b).join(",") !== savedKey;
  const shown = onlyOpen ? lines.filter((l) => !ticked.has(l.id)) : lines;

  /** A reversed entry and its reversal are always ticked together. */
  const toggle = (lineId: number) => {
    const n = new Set(ticked);
    const pair = lines.find((l) => l.id === lineId)?.pair_line_id ?? null;
    const ids = pair !== null && lines.some((l) => l.id === pair) ? [lineId, pair] : [lineId];
    const on = !n.has(lineId);
    for (const id of ids) {
      if (on) n.add(id);
      else n.delete(id);
    }
    setTicked(n);
  };

  const refreshed = async () => {
    invalidateReconciliation();
    await query.refetch();
  };

  const match = async (statementLineId: number, ledgerLineId: number | null) => {
    setBusy(true);
    try {
      await api.put(`${PATHS.reconciliations}/${id}/statement-lines/${statementLineId}`, { journal_entry_line_id: ledgerLineId });
      await refreshed();
    } catch (e) {
      toast.error(ledgerLineId === null ? "Could not unmatch" : "Could not match", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const autoMatch = async () => {
    setBusy(true);
    try {
      const res = await api.post<{ data: { import: { matched: number } } }>(`${PATHS.reconciliations}/${id}/auto-match`);
      toast.success(res.data.import.matched ? `${res.data.import.matched} line(s) matched` : "Nothing new to match");
      await refreshed();
    } catch (e) {
      toast.error("Could not match", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const save = async (): Promise<boolean> => {
    setBusy(true);
    try {
      await api.put(`${PATHS.reconciliations}/${id}/lines`, { line_ids: [...ticked] });
      invalidateReconciliation();
      await query.refetch();
      return true;
    } catch (e) {
      toast.error("Could not save", errorMessage(e));
      return false;
    } finally {
      setBusy(false);
    }
  };

  const complete = async () => {
    if (dirty && !(await save())) return;
    setBusy(true);
    try {
      await api.post(`${PATHS.reconciliations}/${id}/complete`);
      invalidateReconciliation();
      toast.success("Reconciliation completed", rec ? `Statement of ${date(rec.statement_date)}` : undefined);
      await query.refetch();
    } catch (e) {
      toast.error("Could not complete", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const discard = async () => {
    setBusy(true);
    try {
      await api.del(`${PATHS.reconciliations}/${id}`);
      invalidateReconciliation();
      onExit();
    } catch (e) {
      toast.error("Could not discard", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const reopen = async (reason: string) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.reconciliations}/${id}/reopen`, { reason });
      invalidateReconciliation();
      setDialog(null);
      await query.refetch();
    } catch (e) {
      toast.error("Could not reopen", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const columns: Column<ReconciliationLine>[] = [
    ...(editable
      ? ([
          {
            key: "tick",
            header: <span className="sr-only">Tick</span>,
            width: "40px",
            cell: (l) => <input type="checkbox" aria-label={`Tick ${l.entry_number}`} checked={ticked.has(l.id)} onClick={(e) => e.stopPropagation()} onChange={() => toggle(l.id)} />,
          },
        ] as Column<ReconciliationLine>[])
      : []),
    { key: "date", header: "Date", sortValue: (l) => l.entry_date, cell: (l) => <span className="tnum">{date(l.entry_date)}</span> },
    { key: "entry", header: "Entry", hideBelow: "md", sortValue: (l) => l.entry_number, cell: (l) => <span className="font-mono text-[12px]">{l.entry_number}</span> },
    { key: "what", header: "Description", cell: (l) => <span>{l.description ?? l.reference ?? "—"}<span className="block text-[11px] text-fg-muted">{SOURCE_LABEL[l.source] ?? l.source}{l.reference ? ` · ${l.reference}` : ""}</span></span> },
    { key: "in", header: "Money in", align: "right", sortValue: (l) => num(l.debit), cell: (l) => (num(l.debit) ? amount(num(l.debit)) : "") },
    { key: "out", header: "Money out", align: "right", sortValue: (l) => num(l.credit), cell: (l) => (num(l.credit) ? amount(num(l.credit)) : "") },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Bank Reconciliation" }, { label: rec ? date(rec.statement_date) : "…" }]}
        title={rec ? `${rec.bank_account?.name ?? "Bank"} — statement of ${date(rec.statement_date)}` : "Reconciliation"}
        actions={
          <div className="flex flex-wrap gap-2">
            <Button icon={ArrowLeft} variant="ghost" onClick={onExit}>
              Back
            </Button>
            {editable && (
              <>
                <Button icon={Upload} onClick={() => setDialog("import")}>
                  Import statement
                </Button>
                <Button icon={Receipt} onClick={() => { setSeed(null); setDialog("charge"); }}>
                  Bank charge / interest
                </Button>
                <Button variant="ghost" onClick={() => setDialog("entries")}>
                  Bank entries
                </Button>
                <Button variant="ghost" onClick={() => setDialog("statement")}>
                  Edit statement
                </Button>
                <Button variant="ghost" icon={Trash2} onClick={() => setDialog("discard")}>
                  Discard
                </Button>
              </>
            )}
            {rec?.status === "completed" && canManage && (
              <Button icon={Undo2} onClick={() => setDialog("reopen")}>
                Reopen
              </Button>
            )}
          </div>
        }
      />
      <QueryGate query={query}>
        {rec && (
          <>
            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
              <StatCard label="Statement opening" value={amount(opening)} tone="info" />
              <StatCard label="Statement closing" value={amount(closing)} tone="info" />
              <StatCard label="Ticked lines" value={amount(tickedNet)} note={`${ticked.size} line${ticked.size === 1 ? "" : "s"}`} tone="accent" />
              <StatCard label="Difference" value={amount(difference)} tone={difference === 0 ? "success" : "warning"} note={difference === 0 ? "Statement agrees" : "Closing − opening − ticked"} />
              <StatCard label="Not on statement" value={amount(outstanding)} tone="info" note="Ledger lines left unticked" />
            </div>
            {(rec.statement_lines?.length ?? 0) > 0 && <StatementCard rec={rec} lines={lines} editable={editable} busy={busy} onMatch={match} onAutoMatch={autoMatch} onRecord={(s) => { setSeed(s); setDialog("charge"); }} />}
            {rec.status === "completed" && <Notice tone="success" className="mb-4">Completed {rec.completed_at ? date(rec.completed_at) : ""}. Only the lines ticked on this statement are shown.</Notice>}
            <Card>
              <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <label className="flex items-center gap-2 text-[13px]">
                  <input type="checkbox" checked={onlyOpen} onChange={(e) => setOnlyOpen(e.target.checked)} />
                  Show unticked only
                </label>
                {editable && (
                  <div className="flex flex-wrap gap-2">
                    <Button size="sm" variant="ghost" onClick={() => setTicked(new Set(lines.map((l) => l.id)))}>
                      Tick all
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => setTicked(new Set())}>
                      Clear ticks
                    </Button>
                    <Button size="sm" loading={busy} disabled={!dirty} onClick={save}>
                      Save ticks
                    </Button>
                    <Button size="sm" variant="primary" icon={CheckCircle2} loading={busy} disabled={difference !== 0 || (rec.unmatched_statement_count ?? 0) > 0} onClick={complete}>
                      Complete
                    </Button>
                  </div>
                )}
              </div>
              <DataTable
                rows={shown}
                columns={columns}
                rowKey={(l) => String(l.id)}
                onRowClick={editable ? (l) => toggle(l.id) : undefined}
                initialSort={{ key: "date", dir: "asc" }}
                pageSize={50}
                caption="Ledger lines of the bank account"
                empty={<EmptyState icon={ListChecks} title="No ledger lines" description="Nothing is waiting to be reconciled up to this statement date." />}
              />
            </Card>
          </>
        )}
      </QueryGate>

      {dialog === "charge" && rec && <ChargeDialog bankId={rec.bank_account?.id ?? ""} defaultDate={seed?.date ?? rec.statement_date} seed={seed} onClose={() => setDialog(null)} onDone={async () => { setDialog(null); await autoMatch(); }} />}
      {dialog === "import" && rec && <ImportStatementDialog recId={rec.id} hasExisting={(rec.statement_lines?.length ?? 0) > 0} onClose={() => setDialog(null)} onDone={async (r) => { setDialog(null); toast.success("Statement imported", `${r.imported} lines, ${r.matched} matched`); await refreshed(); }} />}
      {dialog === "entries" && rec && <BankEntriesDialog bankId={rec.bank_account?.id ?? ""} canManage={canManage} onClose={() => setDialog(null)} onChanged={refreshed} />}
      {dialog === "statement" && rec && <StatementDialog rec={rec} onClose={() => setDialog(null)} onDone={async () => { setDialog(null); invalidateReconciliation(); await query.refetch(); }} />}
      <ConfirmDialog
        open={dialog === "discard"}
        title="Discard this reconciliation?"
        message="The ticks are removed. The ledger is not changed."
        confirmLabel="Discard"
        tone="danger"
        onCancel={() => setDialog(null)}
        onConfirm={discard}
      />
      <CancelDialog
        open={dialog === "reopen"}
        title="Reopen reconciliation"
        message="The statement becomes editable again. Only the latest reconciliation of an account can be reopened."
        busy={busy}
        confirmLabel="Reopen"
        onCancel={() => setDialog(null)}
        onConfirm={reopen}
      />
    </>
  );
}

/* ───────────────────────────── dialogs ───────────────────────────── */

function StatementDialog({ rec, onClose, onDone }: { rec: BankReconciliation; onClose: () => void; onDone: () => void }) {
  const toast = useToast();
  const [closing, setClosing] = useState(String(num(rec.statement_closing_balance)));
  const [notes, setNotes] = useState(rec.notes ?? "");
  const [busy, setBusy] = useState(false);
  const submit = async () => {
    if (closing.trim() === "" || Number.isNaN(Number(closing))) {
      toast.error("Enter the closing balance");
      return;
    }
    setBusy(true);
    try {
      await api.patch(`${PATHS.reconciliations}/${rec.id}`, { statement_closing_balance: num(closing).toFixed(2), notes: notes.trim() || null });
      onDone();
    } catch (e) {
      toast.error("Could not update", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog
      open
      onClose={onClose}
      title="Edit statement"
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit}>
            Save
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Closing balance" required>
          {(p) => <Input {...p} inputMode="decimal" className="tnum text-right" value={closing} onChange={(e) => setClosing(e.target.value)} />}
        </Field>
        <Field label="Notes">{(p) => <Textarea {...p} value={notes} maxLength={500} onChange={(e) => setNotes(e.target.value)} />}</Field>
      </div>
    </Dialog>
  );
}

function ChargeDialog({ bankId, defaultDate, seed, onClose, onDone }: { bankId: string; defaultDate: string; seed: BankStatementLine | null; onClose: () => void; onDone: () => void }) {
  const toast = useToast();
  const options = useQuery<ReconciliationOptions>(`${PATHS.reconciliations}:options`, async () => (await api.get<{ data: ReconciliationOptions }>(`${PATHS.reconciliations}/options`)).data);
  const [type, setType] = useState<"charge" | "interest">(seed && num(seed.amount) > 0 ? "interest" : "charge");
  const [txDate, setTxDate] = useState(defaultDate);
  const [value, setValue] = useState(seed ? Math.abs(num(seed.amount)).toFixed(2) : "");
  const [counter, setCounter] = useState("");
  const [description, setDescription] = useState(seed?.description ?? "");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    const e: Record<string, string> = {};
    if (!(num(value) > 0)) e.amount = "Enter the amount.";
    if (!counter) e.counter_account_id = type === "charge" ? "Choose the expense account." : "Choose the income account.";
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      await api.post(`accounting/bank-transactions`, {
        bank_account_id: bankId,
        transaction_type: type,
        transaction_date: txDate,
        amount: num(value).toFixed(2),
        counter_account_id: counter,
        description: description.trim() || null,
      });
      toast.success(type === "charge" ? "Bank charge recorded" : "Interest recorded", "It now appears in the lines below.");
      onDone();
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Could not record it", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="Bank charge or interest"
      description="Record something on the statement that the books do not have yet."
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
      <div className="space-y-4">
        <Field label="Type" required>
          {(p) => (
            <Select
              {...p}
              value={type}
              onChange={(e) => {
                setType(e.target.value as "charge" | "interest");
                setCounter("");
              }}
            >
              <option value="charge">Bank charge (money out)</option>
              <option value="interest">Interest received (money in)</option>
            </Select>
          )}
        </Field>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Date" required error={errors.transaction_date}>
            {(p) => <DateInput {...p} value={txDate} onChange={(e) => setTxDate(e.target.value)} />}
          </Field>
          <Field label="Amount (LKR)" required error={errors.amount}>
            {(p) => <Input {...p} inputMode="decimal" className="tnum text-right" value={value} onChange={(e) => setValue(e.target.value)} />}
          </Field>
        </div>
        <Field label={type === "charge" ? "Charged to (expense account)" : "Credited to (income account)"} required error={errors.counter_account_id}>
          {(p) => (
            <Select {...p} value={counter} onChange={(e) => setCounter(e.target.value)}>
              <option value="">Choose an account…</option>
              {(options.data?.counter_accounts ?? []).map((a) => (
                <option key={a.id} value={a.id}>
                  {a.code} · {a.name}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Description">{(p) => <Input {...p} value={description} maxLength={500} onChange={(e) => setDescription(e.target.value)} />}</Field>
      </div>
    </Dialog>
  );
}
