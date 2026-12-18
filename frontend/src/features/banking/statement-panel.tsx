"use client";

import { Link2, Link2Off, Receipt, Undo2, Upload } from "lucide-react";
import { useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Field, Select, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage, fetchAll } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { BankReconciliation, BankStatementLine, BankTransaction, ReconciliationLine } from "@/lib/api/types";
import { amount, date, num } from "@/lib/format";

export interface StatementRow {
  date: string;
  description: string | null;
  reference: string | null;
  amount: string;
}

/** Splits one CSV line, honouring double quotes. */
function splitCsv(line: string): string[] {
  const out: string[] = [];
  let cur = "";
  let quoted = false;
  for (let i = 0; i < line.length; i++) {
    const ch = line[i];
    if (quoted) {
      if (ch === '"' && line[i + 1] === '"') {
        cur += '"';
        i++;
      } else if (ch === '"') quoted = false;
      else cur += ch;
    } else if (ch === '"') quoted = true;
    else if (ch === "," || ch === "\t" || ch === ";") {
      out.push(cur.trim());
      cur = "";
    } else cur += ch;
  }
  out.push(cur.trim());
  return out;
}

function toIsoDate(raw: string): string | null {
  const s = raw.trim();
  let m = /^(\d{4})[-/](\d{1,2})[-/](\d{1,2})$/.exec(s);
  if (m) return `${m[1]}-${m[2].padStart(2, "0")}-${m[3].padStart(2, "0")}`;
  m = /^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$/.exec(s);
  if (m) return `${m[3]}-${m[2].padStart(2, "0")}-${m[1].padStart(2, "0")}`;
  return null;
}

const toNumber = (raw: string | undefined): number | null => {
  const s = (raw ?? "").replace(/[,\s]/g, "").replace(/^\((.*)\)$/, "-$1");
  if (s === "") return null;
  const n = Number(s);
  return Number.isFinite(n) ? n : null;
};

/**
 * Reads a bank statement export. The first row names the columns: a date, a description, an
 * optional reference and either one signed "amount" column or separate debit/withdrawal and
 * credit/deposit columns. Money in is positive, money out negative.
 */
export function parseStatement(text: string): { rows: StatementRow[]; error?: string } {
  const lines = text.split(/\r?\n/).filter((l) => l.trim() !== "");
  if (lines.length < 2) return { rows: [], error: "Paste the statement with its header row, or choose a CSV file." };
  const header = splitCsv(lines[0]).map((h) => h.toLowerCase());
  const find = (...names: string[]) => header.findIndex((h) => names.some((n) => h.includes(n)));
  const iDate = find("date");
  const iDesc = find("description", "details", "narration", "particulars", "remarks");
  const iRef = find("reference", "ref", "cheque", "chq");
  const iAmount = header.findIndex((h) => h === "amount" || h.startsWith("amount"));
  const iOut = find("debit", "withdraw", "paid out", "money out");
  const iIn = find("credit", "deposit", "paid in", "money in");
  if (iDate < 0 || (iAmount < 0 && (iOut < 0 || iIn < 0))) return { rows: [], error: "The header row needs a Date column and either an Amount column or Debit and Credit columns." };

  const rows: StatementRow[] = [];
  for (let n = 1; n < lines.length; n++) {
    const cells = splitCsv(lines[n]);
    const day = toIsoDate(cells[iDate] ?? "");
    if (!day) return { rows: [], error: `Line ${n + 1}: "${cells[iDate] ?? ""}" is not a date (use YYYY-MM-DD or DD/MM/YYYY).` };
    let value: number | null;
    if (iAmount >= 0) value = toNumber(cells[iAmount]);
    else {
      const out = toNumber(cells[iOut]);
      const inn = toNumber(cells[iIn]);
      value = (inn ?? 0) - (out ?? 0);
      if (out === null && inn === null) value = null;
    }
    if (value === null) return { rows: [], error: `Line ${n + 1}: the amount is missing or not a number.` };
    if (value === 0) continue;
    rows.push({ date: day, description: iDesc >= 0 ? cells[iDesc] || null : null, reference: iRef >= 0 ? cells[iRef] || null : null, amount: value.toFixed(2) });
  }
  return rows.length ? { rows } : { rows, error: "No statement lines found." };
}

export function ImportStatementDialog({ recId, hasExisting, onClose, onDone }: { recId: string; hasExisting: boolean; onClose: () => void; onDone: (r: { imported: number; matched: number }) => void }) {
  const toast = useToast();
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const parsed = text.trim() ? parseStatement(text) : null;

  const submit = async () => {
    if (!parsed || parsed.error) return;
    setBusy(true);
    try {
      const res = await api.post<{ data: { import: { imported: number; matched: number } } }>(`${PATHS.reconciliations}/${recId}/statement`, { lines: parsed.rows });
      onDone(res.data.import);
    } catch (e) {
      toast.error("Could not import the statement", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="Import bank statement"
      description="Each statement line is matched to a ledger line with the same amount and a close date."
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" icon={Upload} loading={busy} disabled={!parsed || !!parsed.error} onClick={submit}>
            Import {parsed && !parsed.error ? `${parsed.rows.length} lines` : ""}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {hasExisting && <Notice tone="warning">The lines imported earlier are replaced, and their matches are cleared.</Notice>}
        <Field label="CSV file" hint="Columns: Date, Description, Reference (optional), then Amount (money in positive, out negative) or Debit and Credit.">
          {(p) => (
            <input
              {...p}
              type="file"
              accept=".csv,.txt,text/csv"
              onChange={async (e) => {
                const file = e.target.files?.[0];
                if (file) setText(await file.text());
              }}
            />
          )}
        </Field>
        <Field label="Or paste the lines" error={parsed?.error}>
          {(p) => <Textarea {...p} rows={7} value={text} placeholder={"Date,Description,Amount\n2026-12-08,Cash deposit,600.00\n2026-12-09,Monthly fee,-25.00"} onChange={(e) => setText(e.target.value)} />}
        </Field>
        {parsed && !parsed.error && (
          <p className="text-[13px] text-fg-muted">
            {parsed.rows.length} lines · in {amount(parsed.rows.filter((r) => num(r.amount) > 0).reduce((a, r) => a + num(r.amount), 0))} · out{" "}
            {amount(-parsed.rows.filter((r) => num(r.amount) < 0).reduce((a, r) => a + num(r.amount), 0))}
          </p>
        )}
      </div>
    </Dialog>
  );
}

/** The imported statement: what matched, what did not, and the way to fix each unmatched line. */
export function StatementCard({
  rec,
  lines,
  editable,
  busy,
  onMatch,
  onRecord,
  onAutoMatch,
}: {
  rec: BankReconciliation;
  lines: ReconciliationLine[];
  editable: boolean;
  busy: boolean;
  onMatch: (statementLineId: number, ledgerLineId: number | null) => Promise<void>;
  onRecord: (s: BankStatementLine) => void;
  onAutoMatch: () => void;
}) {
  const [matching, setMatching] = useState<BankStatementLine | null>(null);
  const statement = rec.statement_lines ?? [];
  const unmatched = rec.unmatched_statement_count ?? 0;
  const ledgerById = new Map(lines.map((l) => [l.id, l]));

  const columns: Column<BankStatementLine>[] = [
    { key: "date", header: "Date", sortValue: (s) => s.date, cell: (s) => <span className="tnum">{date(s.date)}</span> },
    { key: "what", header: "Statement line", cell: (s) => <span>{s.description ?? "—"}{s.reference ? <span className="block text-[11px] text-fg-muted">{s.reference}</span> : null}</span> },
    { key: "amount", header: "Amount", align: "right", sortValue: (s) => num(s.amount), cell: (s) => <span className={num(s.amount) < 0 ? "text-danger" : ""}>{amount(num(s.amount))}</span> },
    {
      key: "match",
      header: "Matched to",
      cell: (s) => {
        const l = s.matched_line_id === null ? null : ledgerById.get(s.matched_line_id);
        if (s.matched_line_id === null) return <StatusBadge status="Not matched" />;
        return (
          <span>
            <span className="font-mono text-[12px]">{l?.entry_number ?? `#${s.matched_line_id}`}</span>
            <span className="block text-[11px] text-fg-muted">{s.match_method === "manual" ? "Matched by hand" : "Matched automatically"}</span>
          </span>
        );
      },
    },
    ...(editable
      ? ([
          {
            key: "actions",
            header: <span className="sr-only">Actions</span>,
            align: "right",
            cell: (s) =>
              s.matched_line_id === null ? (
                <div className="flex justify-end gap-1">
                  <Button size="sm" variant="ghost" icon={Link2} onClick={() => setMatching(s)}>
                    Match
                  </Button>
                  <Button size="sm" variant="ghost" icon={Receipt} onClick={() => onRecord(s)}>
                    Record
                  </Button>
                </div>
              ) : (
                <Button size="sm" variant="ghost" icon={Link2Off} disabled={busy} onClick={() => onMatch(s.id, null)}>
                  Unmatch
                </Button>
              ),
          },
        ] as Column<BankStatementLine>[])
      : []),
  ];

  // Ledger lines with the same amount that no other statement line has taken.
  const options = matching ? lines.filter((l) => num(l.debit) - num(l.credit) === num(matching.amount) && l.statement_line_id === null) : [];

  return (
    <Card className="mb-5">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
        <div>
          <div className="font-medium">Bank statement</div>
          <div className="text-[12px] text-fg-muted">
            {statement.length} lines · {unmatched === 0 ? "all matched" : `${unmatched} not matched`}
          </div>
        </div>
        {editable && unmatched > 0 && (
          <Button size="sm" loading={busy} onClick={onAutoMatch}>
            Match again
          </Button>
        )}
      </div>
      <DataTable rows={statement} columns={columns} rowKey={(s) => String(s.id)} initialSort={{ key: "date", dir: "asc" }} pageSize={25} caption="Imported bank statement lines" />
      {unmatched > 0 && editable && <p className="px-4 py-3 text-[12px] text-fg-muted">Record a bank charge or interest the books are missing, then choose Match again. The reconciliation cannot be completed while a statement line is unmatched.</p>}

      {matching && (
        <Dialog
          open
          onClose={() => setMatching(null)}
          title="Match to a ledger line"
          description={`${matching.description ?? "Statement line"} · ${amount(num(matching.amount))} on ${date(matching.date)}`}
          footer={
            <Button variant="ghost" onClick={() => setMatching(null)}>
              Cancel
            </Button>
          }
        >
          {options.length === 0 ? (
            <Notice tone="warning">No unmatched ledger line has exactly this amount. Record the missing entry first.</Notice>
          ) : (
            <Field label="Ledger line">
              {(p) => (
                <Select
                  {...p}
                  defaultValue=""
                  onChange={async (e) => {
                    if (!e.target.value) return;
                    await onMatch(matching.id, Number(e.target.value));
                    setMatching(null);
                  }}
                >
                  <option value="">Choose…</option>
                  {options.map((l) => (
                    <option key={l.id} value={l.id}>
                      {date(l.entry_date)} · {l.entry_number} · {l.description ?? l.reference ?? l.source}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
          )}
        </Dialog>
      )}
    </Card>
  );
}

/** Bank charges and interest recorded for the account, with a way to reverse a mistake. */
export function BankEntriesDialog({ bankId, canManage, onClose, onChanged }: { bankId: string; canManage: boolean; onClose: () => void; onChanged: () => void }) {
  const toast = useToast();
  const list = useQuery<BankTransaction[]>(`accounting/bank-transactions:${bankId}`, () => fetchAll<BankTransaction>("accounting/bank-transactions", { bank_account_id: bankId }, 100, 5));
  const [reversing, setReversing] = useState<BankTransaction | null>(null);
  const [busy, setBusy] = useState(false);

  const reverse = async (reason: string) => {
    if (!reversing) return;
    setBusy(true);
    try {
      await api.post(`accounting/bank-transactions/${reversing.id}/reverse`, { reason });
      toast.success("Reversed", `${reversing.transaction_number} is cancelled in the ledger.`);
      setReversing(null);
      await list.refetch();
      onChanged();
    } catch (e) {
      toast.error("Could not reverse it", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const columns: Column<BankTransaction>[] = [
    { key: "no", header: "Number", cell: (t) => <span className="font-mono text-[12px]">{t.transaction_number}</span> },
    { key: "date", header: "Date", sortValue: (t) => t.transaction_date, cell: (t) => <span className="tnum">{date(t.transaction_date)}</span> },
    { key: "type", header: "Type", cell: (t) => (t.transaction_type === "charge" ? "Bank charge" : "Interest") },
    { key: "amount", header: "Amount", align: "right", cell: (t) => amount(num(t.amount)) },
    { key: "status", header: "Status", cell: (t) => <StatusBadge status={t.status === "posted" ? "Posted" : "Reversed"} /> },
    ...(canManage
      ? ([
          {
            key: "act",
            header: <span className="sr-only">Actions</span>,
            align: "right",
            cell: (t) =>
              t.status === "posted" ? (
                <Button size="sm" variant="ghost" icon={Undo2} onClick={() => setReversing(t)}>
                  Reverse
                </Button>
              ) : null,
          },
        ] as Column<BankTransaction>[])
      : []),
  ];

  return (
    <>
      <Dialog open onClose={onClose} size="lg" title="Bank charges and interest" description="Entries recorded from reconciliations. A reversal shows as a second line in the ledger and is ticked together with the original." footer={<Button onClick={onClose}>Close</Button>}>
        <DataTable rows={list.data ?? []} columns={columns} rowKey={(t) => t.id} initialSort={{ key: "date", dir: "desc" }} pageSize={10} caption="Bank charges and interest" />
      </Dialog>
      <CancelDialog
        open={!!reversing}
        title="Reverse bank entry"
        message="The entry is cancelled in the ledger. A completed reconciliation that includes it must be reopened first."
        busy={busy}
        confirmLabel="Reverse"
        onCancel={() => setReversing(null)}
        onConfirm={reverse}
      />
    </>
  );
}
