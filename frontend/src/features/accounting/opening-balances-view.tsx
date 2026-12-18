"use client";

import { CheckCircle2, Upload } from "lucide-react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DateInput, Field, Select, Textarea } from "@/components/ui/form";
import { PageHeader } from "@/components/ui/page";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { OpeningBalanceResult } from "@/lib/api/types";
import { amount, num } from "@/lib/format";
import { useToday } from "@/lib/use-today";

interface BranchRef {
  id: string;
  code: string;
  name: string;
}

interface Line {
  account_code: string;
  debit?: string;
  credit?: string;
}

/** Reads "account code, debit, credit" rows; a header row is skipped. */
function parseLines(text: string): { lines: Line[]; error?: string } {
  const lines: Line[] = [];
  for (const [i, raw] of text.split(/\r?\n/).entries()) {
    if (!raw.trim()) continue;
    const cells = raw.split(/[,\t;]/).map((c) => c.trim().replace(/^"|"$/g, ""));
    if (i === 0 && Number.isNaN(Number((cells[1] ?? "").replace(/,/g, "")))) continue;
    const debit = Number((cells[1] ?? "").replace(/,/g, "") || 0);
    const credit = Number((cells[2] ?? "").replace(/,/g, "") || 0);
    if (!cells[0] || Number.isNaN(debit) || Number.isNaN(credit) || (debit > 0) === (credit > 0)) return { lines: [], error: `Line ${i + 1}: use "account code, debit, credit" with one amount.` };
    lines.push(debit > 0 ? { account_code: cells[0], debit: debit.toFixed(2) } : { account_code: cells[0], credit: credit.toFixed(2) });
  }
  return lines.length ? { lines } : { lines, error: "Paste or choose the opening balance lines." };
}

export function OpeningBalancesView() {
  const toast = useToast();
  const today = useToday() ?? "";
  const branches = useQuery<BranchRef[]>(`${PATHS.branches}:ob`, async () => (await api.get<{ data: BranchRef[] }>(PATHS.branches)).data);
  const [branch, setBranch] = useState("");
  const [asOf, setAsOf] = useState("");
  const [text, setText] = useState("");
  const [result, setResult] = useState<{ posted: boolean; data: OpeningBalanceResult } | null>(null);
  const [error, setError] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const branchId = branch || branches.data?.[0]?.id || "";
  const parsed = text.trim() ? parseLines(text) : null;

  const send = async (validateOnly: boolean) => {
    if (!parsed || parsed.error) return;
    setBusy(true);
    setError([]);
    try {
      const res = await api.post<{ data: OpeningBalanceResult }>("accounting/opening-balances", { branch_id: branchId, as_of: asOf || today, lines: parsed.lines, validate_only: validateOnly });
      setResult({ posted: !validateOnly, data: res.data });
      if (!validateOnly) toast.success("Opening balances posted", res.data.journal_entry ?? undefined);
    } catch (e) {
      setResult(null);
      if (e instanceof ApiError) {
        const problems = (e.details as { problems?: string[] } | undefined)?.problems;
        setError(problems?.length ? problems : [errorMessage(e)]);
      } else setError([errorMessage(e)]);
    } finally {
      setBusy(false);
    }
  };

  const equity = result ? num(result.data.balancing_to_equity) : 0;
  return (
    <>
      <PageHeader
        crumbs={[{ label: "Accounting" }, { label: "Opening Balances" }]}
        title="Opening Balances"
        description="Load the ledger balances of the previous system as one journal. Customer, supplier and stock balances are loaded separately."
      />
      <Card className="max-w-3xl p-4">
        <div className="space-y-4">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Branch" required>
              {(p) => (
                <Select {...p} value={branchId} onChange={(e) => setBranch(e.target.value)}>
                  {(branches.data ?? []).map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            <Field label="Balances as at" required hint="Usually the day before trading starts in the new system.">
              {(p) => <DateInput {...p} value={asOf || today} max={today || undefined} onChange={(e) => setAsOf(e.target.value)} />}
            </Field>
          </div>
          <Field label="Lines" hint="One per line: account code, debit, credit. For example 1010,250000,  or 2510,,500000." error={parsed?.error}>
            {(p) => (
              <>
                <input
                  type="file"
                  accept=".csv,.txt,text/csv"
                  className="mb-2 block text-[13px]"
                  onChange={async (e) => {
                    const file = e.target.files?.[0];
                    if (file) {
                      setText(await file.text());
                      setResult(null);
                    }
                  }}
                />
                <Textarea {...p} rows={9} value={text} placeholder={"Account,Debit,Credit\n1010,250000,\n1510,1200000,\n2510,,500000"} onChange={(e) => { setText(e.target.value); setResult(null); }} />
              </>
            )}
          </Field>
          {error.map((m) => (
            <Notice key={m} tone="danger">
              {m}
            </Notice>
          ))}
          {result && (
            <Notice tone={result.posted ? "success" : "info"}>
              {result.posted ? `Posted as ${result.data.journal_entry}. ` : "Checked, nothing posted yet. "}
              {result.data.lines} lines, total LKR {amount(num(result.data.total_debit))}.
              {equity !== 0 && ` ${amount(Math.abs(equity))} ${equity > 0 ? "credited to" : "debited to"} Opening Balance Equity: move it to capital and retained earnings.`}
            </Notice>
          )}
          <div className="flex flex-wrap gap-2">
            <Button icon={CheckCircle2} loading={busy} disabled={!parsed || !!parsed.error} onClick={() => send(true)}>
              Check
            </Button>
            <Button variant="primary" icon={Upload} loading={busy} disabled={!parsed || !!parsed.error || !result || result.posted} onClick={() => send(false)}>
              Post opening balances
            </Button>
          </div>
        </div>
      </Card>
    </>
  );
}
