"use client";

import { Landmark, Plus, Power, PowerOff, Wallet } from "lucide-react";
import { useEffect, useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, Pagination, type Column } from "@/components/ui/data-table";
import { Field, FormSection, Input, SearchInput, Select } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { PageHeader, Toolbar } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { int, money, num } from "@/lib/format";
import { useSession } from "@/lib/session";

const ACCOUNTS = "accounting/cash-bank-accounts";

type Ref = { id: string; code: string; name: string };

interface CashBankAccount {
  id: string;
  code: string;
  name: string;
  account_kind: "cash" | "bank";
  purpose: "cash" | "float" | "bank";
  branch: Ref | null;
  bank: { id: number; code: string; name: string } | null;
  bank_branch: string | null;
  account_number: string | null;
  currency_code: string;
  gl_account: Ref | null;
  sales_representative: Ref | null;
  balance: string;
  is_active: boolean;
}

interface Options {
  branches: Ref[];
  banks: { id: number; code: string; name: string }[];
  sales_representatives: (Ref & { float_code: string | null })[];
  gl_accounts: Ref[];
  next_gl_codes: Record<"cash" | "float" | "bank", string | null>;
}

const PURPOSE_LABEL = { cash: "Cash in hand", float: "Representative float", bank: "Bank account" } as const;

const useOptions = (enabled: boolean) =>
  useQuery<Options>(enabled ? `${ACCOUNTS}/options` : null, async () => (await api.get<{ data: Options }>(`${ACCOUNTS}/options`)).data);

/** Refresh every list that shows cash and bank accounts, including the receipt form's. */
function refreshAccounts() {
  invalidate(ACCOUNTS);
  invalidate("collections/cash-bank-accounts");
}

/**
 * Cash in hand, representative cash floats and bank accounts. Each posts to its own ledger
 * account; a representative needs an active float to record cash and cheque collections.
 */
export function CashBankAccountsView() {
  const { can } = useSession();
  const canManage = can("accounting.accounts.manage");
  const [search, setSearch] = useState("");
  const [term, setTerm] = useState("");
  const [kind, setKind] = useState("");
  const [active, setActive] = useState("1");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [editing, setEditing] = useState<CashBankAccount | "new" | null>(null);

  useEffect(() => {
    const t = setTimeout(() => {
      setTerm(search.trim());
      setPage(1);
    }, 350);
    return () => clearTimeout(t);
  }, [search]);

  const query = { search: term, account_kind: kind, is_active: active, page, per_page: perPage };
  const accounts = useQuery(`${ACCOUNTS}:${JSON.stringify(query)}`, async () => {
    const params = Object.fromEntries(Object.entries(query).filter(([, v]) => v !== ""));
    const res = await api.get<{ data: CashBankAccount[]; meta: { total: number; last_page: number } }>(ACCOUNTS, params);
    return { rows: res.data, total: res.meta.total, lastPage: res.meta.last_page };
  });
  const options = useOptions(canManage);
  const withoutFloat = (options.data?.sales_representatives ?? []).filter((r) => !r.float_code);
  const result = accounts.data;

  const columns: Column<CashBankAccount>[] = [
    {
      key: "account",
      header: "Account",
      cell: (a) => (
        <div className="min-w-0">
          <div className="truncate text-fg">{a.name}</div>
          <div className="font-mono text-[11px] text-fg-muted">{a.code}</div>
        </div>
      ),
    },
    {
      key: "purpose",
      header: "Type",
      cell: (a) => <Badge tone={a.purpose === "bank" ? "info" : a.purpose === "float" ? "warning" : "neutral"}>{PURPOSE_LABEL[a.purpose]}</Badge>,
    },
    {
      key: "holder",
      header: "Representative / bank",
      hideBelow: "md",
      cell: (a) =>
        a.sales_representative ? (
          `${a.sales_representative.name} (${a.sales_representative.code})`
        ) : a.account_kind === "bank" ? (
          [a.bank?.name, a.account_number].filter(Boolean).join(" · ") || <span className="text-fg-subtle">—</span>
        ) : (
          <span className="text-fg-subtle">—</span>
        ),
    },
    { key: "branch", header: "Branch", hideBelow: "lg", cell: (a) => a.branch?.name ?? "—" },
    {
      key: "ledger",
      header: "Ledger",
      hideBelow: "lg",
      cell: (a) => (a.gl_account ? <span className="font-mono text-[12px]">{a.gl_account.code}</span> : "—"),
    },
    { key: "balance", header: "Balance", align: "right", cell: (a) => <span className="tnum font-medium">{money(num(a.balance))}</span> },
    { key: "status", header: "Status", cell: (a) => (a.is_active ? <Badge tone="success">Active</Badge> : <Badge tone="neutral">Inactive</Badge>) },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Finance" }, { label: "Cash & Bank Accounts" }]}
        title="Cash & Bank Accounts"
        description="Where collected money is kept: cash in hand, each sales representative's cash float, and bank accounts. Each has its own ledger account."
        actions={
          canManage ? (
            <Button variant="primary" icon={Plus} onClick={() => setEditing("new")}>
              New account
            </Button>
          ) : undefined
        }
      />
      {withoutFloat.length > 0 && (
        <Notice tone="warning" title={`${int(withoutFloat.length)} sales representative${withoutFloat.length === 1 ? " has" : "s have"} no cash float`} className="mb-4">
          {withoutFloat
            .slice(0, 6)
            .map((r) => r.name)
            .join(", ")}
          {withoutFloat.length > 6 ? " and others" : ""}. Without a float they cannot record cash or cheque collections, and their cash sales go to the branch cash account.
        </Notice>
      )}
      <Card>
        <Toolbar right={result ? <span className="tnum">{int(result.total)} accounts</span> : undefined}>
          <SearchInput value={search} onChange={setSearch} placeholder="Code, name or account number…" className="sm:w-72" label="Search accounts" />
          <Select aria-label="Filter by kind" value={kind} onChange={(e) => (setKind(e.target.value), setPage(1))} className="sm:w-36">
            <option value="">Cash and bank</option>
            <option value="cash">Cash</option>
            <option value="bank">Bank</option>
          </Select>
          <Select aria-label="Filter by status" value={active} onChange={(e) => (setActive(e.target.value), setPage(1))} className="sm:w-36">
            <option value="1">Active</option>
            <option value="0">Inactive</option>
            <option value="">Any status</option>
          </Select>
        </Toolbar>
        <QueryGate query={accounts}>
          <DataTable
            rows={result?.rows ?? []}
            columns={columns}
            rowKey={(a) => a.id}
            onRowClick={canManage ? (a) => setEditing(a) : undefined}
            paginate={false}
            caption="Cash and bank accounts"
            empty={<EmptyState icon={Wallet} title="No accounts match" description="Clear the filters, or add an account." />}
          />
          {result && result.total > 0 && (
            <Pagination
              page={page}
              pages={Math.max(1, result.lastPage)}
              total={result.total}
              pageSize={perPage}
              onPage={setPage}
              onPageSize={(n) => {
                setPerPage(n);
                setPage(1);
              }}
            />
          )}
        </QueryGate>
      </Card>
      {editing && options.data && <AccountDialog account={editing === "new" ? null : editing} options={options.data} onClose={() => setEditing(null)} />}
    </>
  );
}

function AccountDialog({ account, options, onClose }: { account: CashBankAccount | null; options: Options; onClose: () => void }) {
  const toast = useToast();
  const creating = account === null;
  const [kind, setKind] = useState<"cash" | "bank">(account?.account_kind ?? "cash");
  const [code, setCode] = useState(account?.code ?? "");
  const [name, setName] = useState(account?.name ?? "");
  const [branchId, setBranchId] = useState(account?.branch?.id ?? options.branches[0]?.id ?? "");
  const [repId, setRepId] = useState(account?.sales_representative?.id ?? "");
  const [bankId, setBankId] = useState(account?.bank ? String(account.bank.id) : "");
  const [bankBranch, setBankBranch] = useState(account?.bank_branch ?? "");
  const [accountNumber, setAccountNumber] = useState(account?.account_number ?? "");
  const [glAccountId, setGlAccountId] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [failure, setFailure] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [idempotencyKey] = useState(() => crypto.randomUUID());

  const purpose = kind === "bank" ? "bank" : repId ? "float" : "cash";
  const nextCode = options.next_gl_codes[purpose];
  // A representative who already has an active float elsewhere cannot get a second one.
  const reps = options.sales_representatives.filter((r) => !r.float_code || r.id === account?.sales_representative?.id);

  const chooseRep = (id: string) => {
    setRepId(id);
    const rep = options.sales_representatives.find((r) => r.id === id);
    if (creating && rep && !name) setName(`Cash float - ${rep.name}`);
    if (creating && rep && !code) setCode(`FLOAT-${rep.code}`.toUpperCase().replace(/[^0-9A-Z-]/g, "").slice(0, 20));
  };

  const save = async () => {
    setBusy(true);
    setErrors({});
    setFailure(null);
    const bankFields = kind === "bank" ? { bank_id: bankId ? Number(bankId) : null, bank_branch: bankBranch.trim() || null, account_number: accountNumber.trim() || null } : {};
    try {
      if (creating) {
        await api.post(
          ACCOUNTS,
          {
            code: code.trim(),
            name: name.trim(),
            account_kind: kind,
            branch_id: branchId,
            sales_representative_id: kind === "cash" && repId ? repId : null,
            gl_account_id: glAccountId || null,
            ...bankFields,
          },
          idempotencyKey,
        );
        toast.success("Account created", `${code.trim()} is ready to receive money.`);
      } else {
        await api.patch(`${ACCOUNTS}/${account.id}`, {
          name: name.trim(),
          branch_id: branchId,
          ...(kind === "cash" ? { sales_representative_id: repId || null } : bankFields),
        });
        toast.success("Account saved", account.code);
      }
      refreshAccounts();
      onClose();
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fieldErrors).length) setErrors(err.fieldErrors);
      else setFailure(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const toggleActive = async () => {
    if (!account) return;
    setBusy(true);
    setFailure(null);
    try {
      await api.post(`${ACCOUNTS}/${account.id}/${account.is_active ? "deactivate" : "activate"}`, {});
      refreshAccounts();
      toast.success(account.is_active ? "Account deactivated" : "Account activated", account.code);
      onClose();
    } catch (err) {
      setFailure(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={creating ? "New cash or bank account" : account.name}
      description={creating ? "Money collected is kept in one of these accounts." : `${account.code} · ledger ${account.gl_account?.code ?? "—"}`}
      footer={
        <>
          {!creating && (
            <Button variant={account.is_active ? "danger" : "secondary"} icon={account.is_active ? PowerOff : Power} loading={busy} onClick={() => void toggleActive()} className="mr-auto">
              {account.is_active ? "Deactivate" : "Activate"}
            </Button>
          )}
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {creating ? "Create account" : "Save"}
          </Button>
        </>
      }
    >
      <div className="space-y-5">
        {failure && <Notice tone="danger">{failure}</Notice>}
        <FormSection title="Account" icon={Wallet}>
          <Field label="Kind" required hint={creating ? undefined : "The kind cannot change once the account has a ledger."}>
            {(p) => (
              <Select {...p} value={kind} disabled={!creating} onChange={(e) => setKind(e.target.value as "cash" | "bank")}>
                <option value="cash">Cash</option>
                <option value="bank">Bank account</option>
              </Select>
            )}
          </Field>
          <Field label="Branch" required error={errors.branch_id}>
            {(p) => (
              <Select {...p} value={branchId} onChange={(e) => setBranchId(e.target.value)}>
                {options.branches.map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name}
                  </option>
                ))}
              </Select>
            )}
          </Field>
          {kind === "cash" && (
            <Field
              label="Sales representative"
              span={2}
              error={errors.sales_representative_id}
              hint="Pick a representative to make this their cash float. Their cash and cheque collections, and their cash sales, go here."
            >
              {(p) => (
                <Select {...p} value={repId} onChange={(e) => chooseRep(e.target.value)}>
                  <option value="">None: branch cash in hand</option>
                  {reps.map((r) => (
                    <option key={r.id} value={r.id}>
                      {r.name} ({r.code})
                    </option>
                  ))}
                </Select>
              )}
            </Field>
          )}
          <Field label="Code" required error={errors.code} hint={creating ? "Capital letters, digits and dashes." : undefined}>
            {(p) => <Input {...p} value={code} disabled={!creating} maxLength={20} onChange={(e) => setCode(e.target.value.toUpperCase())} />}
          </Field>
          <Field label="Name" required error={errors.name}>
            {(p) => <Input {...p} value={name} maxLength={150} onChange={(e) => setName(e.target.value)} />}
          </Field>
        </FormSection>

        {kind === "bank" && (
          <FormSection title="Bank details" icon={Landmark}>
            <Field label="Bank" error={errors.bank_id}>
              {(p) => (
                <Select {...p} value={bankId} onChange={(e) => setBankId(e.target.value)}>
                  <option value="">Not set</option>
                  {options.banks.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
            <Field label="Bank branch" error={errors.bank_branch}>
              {(p) => <Input {...p} value={bankBranch} maxLength={100} onChange={(e) => setBankBranch(e.target.value)} />}
            </Field>
            <Field label="Account number" error={errors.account_number}>
              {(p) => <Input {...p} value={accountNumber} maxLength={40} onChange={(e) => setAccountNumber(e.target.value)} />}
            </Field>
          </FormSection>
        )}

        {creating && (
          <FormSection title="Ledger account" columns={1}>
            <Field
              label="Post to"
              error={errors.gl_account_id}
              hint={
                glAccountId
                  ? "The chosen ledger account will hold this account's balance. It cannot be shared with another cash or bank account."
                  : nextCode
                    ? `A new ledger account ${nextCode} "${name.trim() || "…"}" is created in the chart of accounts.`
                    : "No free ledger code is left for this kind; choose an existing ledger account."
              }
            >
              {(p) => (
                <Select {...p} value={glAccountId} onChange={(e) => setGlAccountId(e.target.value)}>
                  <option value="">{nextCode ? `Create new ledger account (${nextCode})` : "Choose a ledger account"}</option>
                  {options.gl_accounts.map((g) => (
                    <option key={g.id} value={g.id}>
                      {g.code} · {g.name}
                    </option>
                  ))}
                </Select>
              )}
            </Field>
          </FormSection>
        )}
      </div>
    </Dialog>
  );
}
