"use client";

import { Banknote, Eye, FileImage, Landmark, Paperclip, Plus, Undo2 } from "lucide-react";
import { useMemo, useRef, useState } from "react";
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
import { ApiError, api, errorMessage, fetchAll, openFile } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import type { BankDeposit, DepositOptions } from "@/lib/api/types";
import { amount, date, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useToday } from "@/lib/use-today";

const MAX_SLIP_BYTES = 5 * 1024 * 1024;
const SLIP_TYPES = ["image/jpeg", "image/png", "image/webp", "application/pdf"];

function invalidateDeposits() {
  invalidate(PATHS.deposits, PATHS.cheques, "accounting/cash-bank-accounts", "accounting/reports", "reports");
}

function slipProblem(file: File | null): string {
  if (!file) return "";
  if (!SLIP_TYPES.includes(file.type)) return "Upload a JPG, PNG, WEBP or PDF file.";
  if (file.size > MAX_SLIP_BYTES) return "The file is larger than 5 MB.";
  return "";
}

export function DepositsView() {
  const { can } = useSession();
  const manage = can("accounting.deposits.manage");
  const [type, setType] = useState("");
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<string | null>(null);

  const filters = { deposit_type: type || undefined, status: status || undefined, date_from: from || undefined, date_to: to || undefined };
  const deposits = useQuery<BankDeposit[]>(`${PATHS.deposits}:list:${JSON.stringify(filters)}`, () => fetchAll<BankDeposit>(PATHS.deposits, filters, 100, 10));

  const rows = useMemo(() => {
    const t = q.trim().toLowerCase();
    return (deposits.data ?? []).filter((d) => !t || [d.deposit_number, d.slip_number ?? "", d.bank_account?.name ?? ""].some((f) => f.toLowerCase().includes(t)));
  }, [deposits.data, q]);

  const posted = rows.filter((d) => d.status === "posted");
  const cash = posted.filter((d) => d.deposit_type === "cash");
  const sum = (list: BankDeposit[]) => list.reduce((a, d) => a + num(d.amount), 0);
  const missingSlip = posted.filter((d) => d.deposit_type === "cash" && d.slips.length === 0);

  const columns: Column<BankDeposit>[] = [
    { key: "number", header: "Deposit", sortValue: (d) => d.deposit_number, cell: (d) => <span className="font-mono text-[12px] font-medium text-accent">{d.deposit_number}</span> },
    { key: "date", header: "Date", sortValue: (d) => d.deposit_date, cell: (d) => <span className="tnum">{date(d.deposit_date)}</span> },
    { key: "type", header: "Type", hideBelow: "md", sortValue: (d) => d.deposit_type, cell: (d) => (d.deposit_type === "cash" ? "Cash" : `Cheques (${d.cheque_count})`) },
    { key: "from", header: "From", hideBelow: "lg", sortValue: (d) => d.from_account?.name ?? "", cell: (d) => d.from_account?.name ?? "—" },
    { key: "bank", header: "Into", sortValue: (d) => d.bank_account?.name ?? "", cell: (d) => <span className="font-medium">{d.bank_account?.name ?? "—"}</span> },
    { key: "slip", header: "Slip", hideBelow: "md", sortValue: (d) => d.slip_number ?? "", cell: (d) => (d.slip_number ? `${d.slip_number}${d.slips.length ? " · photo" : ""}` : d.slips.length ? "Photo" : "—") },
    { key: "amount", header: "Amount (LKR)", align: "right", sortValue: (d) => num(d.amount), cell: (d) => <span className="font-medium">{amount(num(d.amount))}</span> },
    { key: "status", header: "Status", sortValue: (d) => d.status, cell: (d) => <StatusBadge status={d.status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (d) => (
        <Button
          size="sm"
          variant="ghost"
          icon={Eye}
          aria-label={`View ${d.deposit_number}`}
          onClick={(e) => {
            e.stopPropagation();
            setOpenId(d.id);
          }}
        >
          <span className="hidden xl:inline">View</span>
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Bank Deposits" }]}
        title="Bank Deposits"
        description="Take cash to the bank and keep the photo of the bank's slip. Cheque deposits made from the Cheque Register show here too."
        actions={
          manage ? (
            <Button variant="primary" icon={Plus} onClick={() => setCreating(true)}>
              New cash deposit
            </Button>
          ) : undefined
        }
      />
      <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label="Cash deposited (shown)" value={moneyShort(sum(cash))} icon={Banknote} tone="success" note={`${cash.length} deposit${cash.length === 1 ? "" : "s"}`} />
        <StatCard label="Cheques deposited (shown)" value={moneyShort(sum(posted.filter((d) => d.deposit_type === "cheque")))} icon={Landmark} tone="info" />
        <StatCard label="Cash deposits without a slip" value={String(missingSlip.length)} icon={FileImage} tone={missingSlip.length ? "warning" : "success"} note={missingSlip.length ? "Add the bank's slip photo" : "All have a slip"} />
      </div>
      <Card>
        <Toolbar right={<span className="tnum">{rows.length} deposits</span>}>
          <SearchInput value={q} onChange={setQ} placeholder="Deposit no., slip no., bank…" className="sm:w-60" label="Search deposits" />
          <Select aria-label="Filter by type" value={type} onChange={(e) => setType(e.target.value)} className="sm:w-32">
            <option value="">Any type</option>
            <option value="cash">Cash</option>
            <option value="cheque">Cheque</option>
          </Select>
          <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
            <option value="">Any status</option>
            <option value="posted">Posted</option>
            <option value="reversed">Reversed</option>
          </Select>
          <div className="flex items-center gap-1.5">
            <DateInput aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-36" />
            <span className="text-fg-subtle">–</span>
            <DateInput aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-36" />
          </div>
        </Toolbar>
        <QueryGate query={deposits}>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(d) => d.id}
            onRowClick={(d) => setOpenId(d.id)}
            initialSort={{ key: "date", dir: "desc" }}
            caption="Bank deposits"
            empty={<EmptyState icon={Landmark} title="No deposits yet" description="Record a cash deposit when you take cash to the bank." />}
          />
        </QueryGate>
      </Card>

      {creating && (
        <NewDepositDialog
          onClose={() => setCreating(false)}
          onCreated={(d) => {
            setCreating(false);
            invalidateDeposits();
            setOpenId(d.id);
          }}
        />
      )}
      {openId && <DepositDrawer id={openId} manage={manage} onClose={() => setOpenId(null)} />}
    </>
  );
}

/* ───────────────────────────── slip picker ───────────────────────────── */

function SlipPicker({ file, onChange, error }: { file: File | null; onChange: (f: File | null) => void; error?: string }) {
  const ref = useRef<HTMLInputElement>(null);
  return (
    <Field label="Bank slip photo" hint="JPG, PNG, WEBP or PDF, up to 5 MB." error={error}>
      {(p) => (
        <div className="flex items-center gap-2">
          <input
            {...p}
            ref={ref}
            type="file"
            accept=".jpg,.jpeg,.png,.webp,.pdf,image/*,application/pdf"
            className="block w-full text-[13px] file:mr-3 file:rounded-md file:border file:border-border file:bg-surface-muted file:px-3 file:py-1.5 file:text-[13px]"
            onChange={(e) => onChange(e.target.files?.[0] ?? null)}
          />
          {file && (
            <Button
              size="sm"
              variant="ghost"
              onClick={() => {
                onChange(null);
                if (ref.current) ref.current.value = "";
              }}
            >
              Remove
            </Button>
          )}
        </div>
      )}
    </Field>
  );
}

/* ───────────────────────────── new cash deposit ───────────────────────────── */

function NewDepositDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (d: BankDeposit) => void }) {
  const toast = useToast();
  const today = useToday() ?? "";
  const options = useQuery<DepositOptions>(`${PATHS.deposits}:options`, async () => (await api.get<{ data: DepositOptions }>(`${PATHS.deposits}/options`)).data);
  const [fromId, setFromId] = useState("");
  const [bankId, setBankId] = useState("");
  const [depositDate, setDepositDate] = useState("");
  const [value, setValue] = useState("");
  const [slipNo, setSlipNo] = useState("");
  const [notes, setNotes] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const cash = options.data?.cash_accounts ?? [];
  const banks = options.data?.bank_accounts ?? [];
  const from = cash.find((a) => a.id === fromId);
  const eligibleBanks = from ? banks.filter((b) => b.branch_id === from.branch_id) : banks;
  const dateValue = depositDate || today;

  const submit = async () => {
    const e: Record<string, string> = {};
    if (!fromId) e.from_account_id = "Choose the cash account.";
    if (!bankId) e.bank_account_id = "Choose the bank account.";
    if (!(num(value) > 0)) e.amount = "Enter the amount.";
    else if (from && num(value) > num(from.balance)) e.amount = `${from.name} holds only ${amount(num(from.balance))} today.`;
    if (slipProblem(file)) e.slip_image = slipProblem(file);
    setErrors(e);
    if (Object.keys(e).length) return;

    const form = new FormData();
    form.set("from_account_id", fromId);
    form.set("bank_account_id", bankId);
    form.set("deposit_date", dateValue);
    form.set("amount", num(value).toFixed(2));
    if (slipNo.trim()) form.set("slip_number", slipNo.trim());
    if (notes.trim()) form.set("notes", notes.trim());
    if (file) form.set("slip_image", file);

    setBusy(true);
    try {
      const res = await api.postForm<{ data: BankDeposit }>(PATHS.deposits, form);
      toast.success("Deposit recorded", `${res.data.deposit_number}: LKR ${amount(num(res.data.amount))}`);
      onCreated(res.data);
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else toast.error("Could not record the deposit", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="New cash deposit"
      description="Moves cash from a cash account to a bank account."
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={submit}>
            Record deposit
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Cash from" required error={errors.from_account_id}>
          {(p) => (
            <Select
              {...p}
              value={fromId}
              onChange={(e) => {
                setFromId(e.target.value);
                setBankId("");
              }}
            >
              <option value="">Choose a cash account…</option>
              {cash.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.name} — LKR {amount(num(a.balance))}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Field label="Deposit into" required error={errors.bank_account_id}>
          {(p) => (
            <Select {...p} value={bankId} onChange={(e) => setBankId(e.target.value)}>
              <option value="">Choose a bank account…</option>
              {eligibleBanks.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.name} ({a.code})
                </option>
              ))}
            </Select>
          )}
        </Field>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Amount (LKR)" required error={errors.amount}>
            {(p) => <Input {...p} inputMode="decimal" className="tnum text-right" value={value} onChange={(e) => setValue(e.target.value)} />}
          </Field>
          <Field label="Deposit date" required error={errors.deposit_date}>
            {(p) => <DateInput {...p} value={dateValue} max={today || undefined} onChange={(e) => setDepositDate(e.target.value)} />}
          </Field>
        </div>
        <Field label="Slip number" error={errors.slip_number}>
          {(p) => <Input {...p} value={slipNo} maxLength={60} onChange={(e) => setSlipNo(e.target.value)} />}
        </Field>
        <SlipPicker file={file} onChange={setFile} error={errors.slip_image} />
        <Field label="Notes" error={errors.notes}>
          {(p) => <Textarea {...p} value={notes} maxLength={500} onChange={(e) => setNotes(e.target.value)} />}
        </Field>
      </div>
    </Dialog>
  );
}

/* ───────────────────────────── detail ───────────────────────────── */

function DepositDrawer({ id, manage, onClose }: { id: string; manage: boolean; onClose: () => void }) {
  const toast = useToast();
  const query = useQuery<BankDeposit>(`${PATHS.deposits}:${id}`, async () => (await api.get<{ data: BankDeposit }>(`${PATHS.deposits}/${id}`)).data);
  const d = query.data;
  const [reversing, setReversing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [fileError, setFileError] = useState("");

  const reverse = async (reason: string) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.deposits}/${id}/reverse`, { reason });
      invalidateDeposits();
      toast.success("Deposit reversed", d?.deposit_number);
      setReversing(false);
      onClose();
    } catch (e) {
      toast.error("Could not reverse the deposit", errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const upload = async () => {
    const problem = slipProblem(file);
    setFileError(problem);
    if (!file || problem) return;
    const form = new FormData();
    form.set("slip_image", file);
    setBusy(true);
    try {
      await api.postForm(`${PATHS.deposits}/${id}/slip`, form);
      invalidateDeposits();
      toast.success("Slip added", d?.deposit_number);
      setFile(null);
    } catch (e) {
      setFileError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const canReverse = manage && d?.deposit_type === "cash" && d.status === "posted";

  return (
    <>
      <Drawer
        open
        onClose={onClose}
        title={d ? `Deposit ${d.deposit_number}` : "Deposit"}
        subtitle={d ? `LKR ${amount(num(d.amount))}` : undefined}
        badges={d ? <StatusBadge status={d.status} /> : undefined}
        footer={
          canReverse ? (
            <div className="flex justify-end">
              <Button variant="danger" icon={Undo2} onClick={() => setReversing(true)}>
                Reverse deposit
              </Button>
            </div>
          ) : undefined
        }
      >
        <QueryGate query={query}>
          {d && (
            <div className="space-y-5">
              <DetailList
                items={(
                  [
                    ["Type", d.deposit_type === "cash" ? "Cash" : `Cheques (${d.cheque_count})`],
                    ["Date", date(d.deposit_date)],
                    ["From", d.from_account?.name],
                    ["Into", d.bank_account?.name],
                    ["Slip number", d.slip_number],
                    ["Notes", d.notes],
                    ["Reversed", d.reversed_at ? `${date(d.reversed_at)} — ${d.reversal_reason ?? ""}` : null],
                  ] as [string, string | null | undefined][]
                )
                  .filter(([, v]) => v)
                  .map(([k, v]) => [k, v as string])}
              />
              <div>
                <h3 className="mb-2 text-[13px] font-semibold">Bank slip</h3>
                {d.slips.length === 0 ? (
                  <p className="text-[13px] text-fg-muted">No slip photo yet.</p>
                ) : (
                  <ul className="space-y-1.5">
                    {d.slips.map((s) => (
                      <li key={s.id}>
                        <button
                          type="button"
                          className="inline-flex items-center gap-1.5 text-[13px] text-accent hover:underline"
                          onClick={() => openFile(`${PATHS.deposits}/${d.id}/slip/${s.id}`).catch((e) => toast.error("Could not open the slip", errorMessage(e)))}
                        >
                          <Paperclip className="size-3.5" aria-hidden />
                          {s.name} <span className="text-fg-subtle">({Math.max(1, Math.round(s.size_bytes / 1024))} KB)</span>
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
                {manage && d.status === "posted" && d.deposit_type === "cash" && (
                  <div className="mt-3 space-y-2">
                    <SlipPicker file={file} onChange={setFile} error={fileError} />
                    <Button size="sm" icon={Paperclip} disabled={!file} loading={busy} onClick={upload}>
                      Add slip
                    </Button>
                  </div>
                )}
              </div>
              {d.deposit_type === "cheque" && <Notice tone="info">Cheque deposits are cleared or returned from the Cheque Register.</Notice>}
            </div>
          )}
        </QueryGate>
      </Drawer>
      <CancelDialog
        open={reversing}
        title="Reverse cash deposit"
        message="The cash goes back to the cash account and the bank balance drops by the same amount."
        busy={busy}
        confirmLabel="Reverse deposit"
        onCancel={() => setReversing(false)}
        onConfirm={reverse}
      />
    </>
  );
}
