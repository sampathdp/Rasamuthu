"use client";

import { CalendarDays, Lock, Plus, Unlock } from "lucide-react";
import { useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DateInput, Field, Input } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import type { FinancialYear, YearClosingPreview } from "@/lib/api/types";
import { amount, date, num } from "@/lib/format";
import { useSession } from "@/lib/session";

const YEARS = "accounting/financial-years";

function refresh() {
  invalidate(YEARS, "accounting/reports");
}

export function FinancialYearsView() {
  const { can } = useSession();
  const manage = can("accounting.periods.manage");
  const toast = useToast();
  const years = useQuery<FinancialYear[]>(`${YEARS}:list`, async () => (await api.get<{ data: FinancialYear[] }>(YEARS)).data);
  const [creating, setCreating] = useState(false);
  const [closing, setClosing] = useState<FinancialYear | null>(null);
  const [reopening, setReopening] = useState<FinancialYear | null>(null);
  const [reopenPeriod, setReopenPeriod] = useState<{ id: number; name: string } | null>(null);
  const [busy, setBusy] = useState(false);

  const run = async (label: string, call: () => Promise<unknown>) => {
    setBusy(true);
    try {
      await call();
      toast.success(label);
      refresh();
      await years.refetch();
    } catch (e) {
      toast.error("Could not do that", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Accounting" }, { label: "Financial Years" }]}
        title="Financial Years"
        description="Close a month to stop posting into it. Closing the year moves its profit to retained earnings."
        actions={manage ? <Button variant="primary" icon={Plus} onClick={() => setCreating(true)}>New financial year</Button> : undefined}
      />
      <QueryGate query={years}>
        {(years.data ?? []).length === 0 && <EmptyState icon={CalendarDays} title="No financial year" description="Create one before any transaction can be posted." />}
        <div className="space-y-4">
          {(years.data ?? []).map((y) => (
            <Card key={y.id}>
              <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <div>
                  <div className="flex items-center gap-2 font-medium">
                    {y.code} <StatusBadge status={y.status} />
                  </div>
                  <div className="text-[12px] text-fg-muted">
                    {date(y.start_date)} – {date(y.end_date)}
                  </div>
                </div>
                {manage &&
                  (y.status === "open" ? (
                    <Button icon={Lock} onClick={() => setClosing(y)}>
                      Close year
                    </Button>
                  ) : (
                    <Button icon={Unlock} onClick={() => setReopening(y)}>
                      Reopen year
                    </Button>
                  ))}
              </div>
              <div className="grid grid-cols-2 gap-2 p-4 sm:grid-cols-3 lg:grid-cols-6">
                {y.periods.map((p) => (
                  <div key={p.id} className="rounded-lg border border-border p-2.5 text-[13px]">
                    <div className="font-medium">{p.name}</div>
                    <div className="mt-1 flex items-center justify-between">
                      <StatusBadge status={p.status} />
                      {manage && y.status === "open" &&
                        (p.status === "open" ? (
                          <Button size="sm" variant="ghost" disabled={busy} onClick={() => run(`${p.name} closed`, () => api.post(`accounting/periods/${p.id}/close`))}>
                            Close
                          </Button>
                        ) : (
                          <Button size="sm" variant="ghost" disabled={busy} onClick={() => setReopenPeriod({ id: p.id, name: p.name })}>
                            Reopen
                          </Button>
                        ))}
                    </div>
                  </div>
                ))}
              </div>
            </Card>
          ))}
        </div>
      </QueryGate>

      {creating && <NewYearDialog onClose={() => setCreating(false)} onDone={() => { setCreating(false); refresh(); void years.refetch(); }} />}
      {closing && (
        <CloseYearDialog
          year={closing}
          busy={busy}
          onClose={() => setClosing(null)}
          onConfirm={() => run(`${closing.code} closed`, () => api.post(`${YEARS}/${closing.id}/close`)).then(() => setClosing(null))}
        />
      )}
      <CancelDialog
        open={!!reopening}
        title={`Reopen ${reopening?.code ?? ""}`}
        message="The closing entries are reversed and the last month opens again. Say why the year is being reopened."
        busy={busy}
        confirmLabel="Reopen year"
        onCancel={() => setReopening(null)}
        onConfirm={(reason) => {
          const y = reopening;
          setReopening(null);
          if (y) void run(`${y.code} reopened`, () => api.post(`${YEARS}/${y.id}/reopen`, { reason }));
        }}
      />
      <CancelDialog
        open={!!reopenPeriod}
        title={`Reopen ${reopenPeriod?.name ?? ""}`}
        message="Posting into this month is allowed again. The reason is kept in the audit trail."
        busy={busy}
        confirmLabel="Reopen month"
        onCancel={() => setReopenPeriod(null)}
        onConfirm={(reason) => {
          const p = reopenPeriod;
          setReopenPeriod(null);
          if (p) void run(`${p.name} reopened`, () => api.post(`accounting/periods/${p.id}/reopen`, { reason }));
        }}
      />
    </>
  );
}

function CloseYearDialog({ year, busy, onClose, onConfirm }: { year: FinancialYear; busy: boolean; onClose: () => void; onConfirm: () => void }) {
  const preview = useQuery<YearClosingPreview>(`${YEARS}:preview:${year.id}`, async () => (await api.get<{ data: YearClosingPreview }>(`${YEARS}/${year.id}/closing-preview`)).data);
  const p = preview.data;
  const blocked = !p || p.blockers.length > 0;
  return (
    <Dialog
      open
      onClose={onClose}
      title={`Close ${year.code}`}
      description="Every income and expense balance of the year is moved to retained earnings, and all its months are closed."
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} disabled={blocked} onClick={onConfirm}>
            Close year
          </Button>
        </>
      }
    >
      <QueryGate query={preview}>
        {p && (
          <div className="space-y-3 text-[13px]">
            {p.blockers.map((b) => (
              <Notice key={b} tone="warning">
                {b}
              </Notice>
            ))}
            <div>
              {num(p.profit) >= 0 ? "Profit" : "Loss"} moved to retained earnings: <span className="tnum font-semibold">LKR {amount(Math.abs(num(p.profit)))}</span>
            </div>
            <div className="text-fg-muted">{p.branches.length} closing {p.branches.length === 1 ? "entry" : "entries"}, one per branch. A closed year is reopened only with a reason.</div>
          </div>
        )}
      </QueryGate>
    </Dialog>
  );
}

function NewYearDialog({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const toast = useToast();
  const [code, setCode] = useState("");
  const [start, setStart] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const submit = async () => {
    setBusy(true);
    try {
      await api.post(YEARS, { code: code.trim(), start_date: start });
      onDone();
    } catch (e) {
      if (e instanceof ApiError && Object.keys(e.fieldErrors).length) setErrors(e.fieldErrors);
      else toast.error("Could not create the year", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog
      open
      onClose={onClose}
      title="New financial year"
      description="Twelve monthly periods are created from the first day of a month."
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} disabled={!code.trim() || !start} onClick={submit}>
            Create
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Code" required error={errors.code} hint="For example FY2027.">
          {(p) => <Input {...p} value={code} maxLength={20} onChange={(e) => setCode(e.target.value)} />}
        </Field>
        <Field label="Starts on" required error={errors.start_date}>
          {(p) => <DateInput {...p} value={start} onChange={(e) => setStart(e.target.value)} />}
        </Field>
      </div>
    </Dialog>
  );
}
