"use client";

import { CreditCard, Download, FileText, FileUp, MapPin, Pencil, Plus, Power, Receipt, UserCheck, Users, Wallet } from "lucide-react";
import Link from "next/link";
import { useMemo, useState } from "react";
import { Meter } from "@/components/charts/charts";
import { ImportDialog, type ImportColumn } from "@/components/erp/import-dialog";
import { Badge, StatusBadge } from "@/components/ui/badge";
import { Button, ButtonLink } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { SearchInput, Select } from "@/components/ui/form";
import { ConfirmDialog, Drawer } from "@/components/ui/overlay";
import { DetailList, PageHeader, StatCard, Toolbar } from "@/components/ui/page";
import { EmptyState } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { QueryGate } from "@/components/ui/query-gate";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate, useQuery } from "@/lib/api/query";
import { PATHS, outstandingIndex, useAging, useCustomerCategories, useCustomers, useSalesRoutes } from "@/lib/api/resources";
import type { Customer, SalesInvoice } from "@/lib/api/types";
import { downloadCsv } from "@/lib/csv";
import { amount, date, int, money, moneyShort, num } from "@/lib/format";
import { useSession } from "@/lib/session";
import { useHashRoute } from "@/lib/use-hash-route";
import { useToday } from "@/lib/use-today";
import { CustomerFormDialog } from "./customer-form";
import { cityOf, locationOf } from "./customer-location";
import { CustomerStatementView } from "./customer-statement";

const contactOf = (c: Customer) => c.contacts?.find((x) => x.is_primary)?.name ?? c.contacts?.[0]?.name ?? "";

const IMPORT_COLUMNS: ImportColumn[] = [
  { header: "Code", example: "CUS-00001", note: "leave empty for a new customer (code assigned); an existing code updates that customer" },
  { header: "Name", required: true, example: "Lakmal Stores" },
  { header: "Branch Code", required: true, example: "BR-001" },
  { header: "Business Name" },
  { header: "Category Code" },
  { header: "Sales Route Code" },
  { header: "Sales Representative Code" },
  { header: "Price List Code", example: "RETAIL" },
  { header: "Tax Category Code" },
  { header: "Phone", example: "0771234567" },
  { header: "Email" },
  { header: "Business Registration Number" },
  { header: "VAT Registration Number" },
  { header: "NIC Number" },
  { header: "Address Line1", example: "12 Main Street", note: "new customers only" },
  { header: "Address Line2" },
  { header: "City", example: "Wellawaya" },
  { header: "District" },
  { header: "Province" },
  { header: "Postal Code" },
  { header: "Contact Name", note: "new customers only" },
  { header: "Contact Mobile" },
  { header: "Latitude" },
  { header: "Longitude" },
  { header: "Notes" },
];

const IMPORT_NOTES = [
  "Branch, category, route, representative, price list and tax category are given by their code.",
  "Empty cells leave an existing customer's value unchanged. Credit terms are not imported; set them on the customer.",
  "Address and contact columns are used only when a customer is created.",
];

export function CustomersView() {
  const [[view, statementId], go] = useHashRoute();
  if (view === "statement" && statementId) return <CustomerStatementView key={statementId} customerId={statementId} onBack={() => go("")} />;
  return <CustomersList go={go} />;
}

function CustomersList({ go }: { go: (hash: string) => void }) {
  const customers = useCustomers();
  const categories = useCustomerCategories();
  const salesRoutes = useSalesRoutes();
  const { can } = useSession();
  const today = useToday();
  const aging = useAging(today ?? "", Boolean(today) && can("reports.receivables.view"));
  const toast = useToast();

  const [q, setQ] = useState("");
  const [category, setCategory] = useState("");
  const [route, setRoute] = useState("");
  const [status, setStatus] = useState("");
  const [terms, setTerms] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [editing, setEditing] = useState<Customer | null>(null);
  const [viewId, setViewId] = useState<string | null>(null);
  const [confirmStatus, setConfirmStatus] = useState(false);
  const [busy, setBusy] = useState(false);

  const outstanding = useMemo(() => outstandingIndex(aging.data?.rows), [aging.data]);
  const showOutstanding = can("reports.receivables.view");
  const all = useMemo(() => customers.data ?? [], [customers.data]);

  const rows = useMemo(() => {
    const term = q.trim().toLowerCase();
    return all.filter(
      (c) =>
        (!term || [c.name, c.code, c.business_name, c.phone, cityOf(c), c.email, contactOf(c)].some((f) => (f ?? "").toLowerCase().includes(term))) &&
        (!category || c.category?.id === category) &&
        (!route || (route === "none" ? !c.sales_route : c.sales_route?.id === route)) &&
        (!status || c.status === status) &&
        (!terms || (terms === "credit" ? c.credit.is_credit_allowed : !c.credit.is_credit_allowed)),
    );
  }, [all, q, category, route, status, terms]);

  const viewing = viewId ? all.find((c) => c.id === viewId) ?? null : null;
  const recent = useQuery(viewing && can("sales.invoices.view") ? `${PATHS.invoices}:customer:${viewing.id}` : null, async () => {
    const res = await api.get<{ data: SalesInvoice[] }>(PATHS.invoices, { customer_id: viewing!.id, per_page: 6, sort: "-invoice_date" });
    return res.data;
  });

  const filtersOn = !!(q || category || route || status || terms);
  const totalOutstanding = [...outstanding.values()].reduce((a, b) => a + b, 0);
  const overLimit = all.filter((c) => c.credit.is_credit_allowed && (outstanding.get(c.id) ?? 0) > num(c.credit.credit_limit)).length;

  const columns: Column<Customer>[] = [
    { key: "code", header: "Code", sortValue: (c) => c.code, cell: (c) => <span className="font-mono text-[12px] text-fg-muted">{c.code}</span>, width: "96px" },
    {
      key: "name",
      header: "Customer",
      sortValue: (c) => c.name,
      cell: (c) => (
        <div className="min-w-[180px]">
          <div className="font-medium text-fg">{c.name}</div>
          <div className="text-[12px] text-fg-muted">{cityOf(c) || c.business_name || " "}</div>
        </div>
      ),
    },
    {
      key: "route",
      header: "Route",
      sortValue: (c) => c.sales_route?.name ?? "",
      cell: (c) => (c.sales_route ? <span className="text-fg">{c.sales_route.name}</span> : <span className="text-fg-subtle">—</span>),
      hideBelow: "lg",
    },
    {
      key: "category",
      header: "Category",
      sortValue: (c) => c.category?.name ?? "",
      cell: (c) => (c.category ? <Badge>{c.category.name}</Badge> : <span className="text-fg-subtle">—</span>),
      hideBelow: "md",
    },
    {
      key: "contact",
      header: "Contact",
      cell: (c) => (
        <div>
          <div className="text-fg">{contactOf(c) || "—"}</div>
          <div className="text-[12px] text-fg-muted tnum">{c.phone}</div>
        </div>
      ),
      hideBelow: "lg",
    },
    {
      key: "terms",
      header: "Terms",
      sortValue: (c) => (c.credit.is_credit_allowed ? 1 : 0),
      cell: (c) => <span className="text-fg-muted">{c.credit.is_credit_allowed ? `Credit · ${c.credit.credit_days} days` : "Cash only"}</span>,
      hideBelow: "xl",
    },
    {
      key: "limit",
      header: "Credit limit",
      align: "right",
      sortValue: (c) => num(c.credit.credit_limit),
      cell: (c) => (c.credit.is_credit_allowed ? amount(num(c.credit.credit_limit)) : <span className="text-fg-subtle">—</span>),
      hideBelow: "md",
    },
    ...(showOutstanding
      ? [
          {
            key: "outstanding",
            header: "Outstanding",
            align: "right" as const,
            sortValue: (c: Customer) => outstanding.get(c.id) ?? 0,
            cell: (c: Customer) => {
              const o = outstanding.get(c.id) ?? 0;
              const limit = num(c.credit.credit_limit);
              const over = c.credit.is_credit_allowed && o > limit;
              return (
                <div className="ml-auto w-28">
                  <div className={over ? "font-medium text-danger" : "text-fg"}>{amount(o)}</div>
                  {c.credit.is_credit_allowed && limit > 0 && (
                    <div className="mt-1">
                      <Meter value={o} max={limit} tone={over ? "danger" : o / limit > 0.8 ? "warning" : "accent"} label="Credit used" />
                    </div>
                  )}
                </div>
              );
            },
          },
        ]
      : []),
    { key: "status", header: "Status", sortValue: (c) => c.status, cell: (c) => <StatusBadge status={c.status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Actions</span>,
      align: "right",
      cell: (c) => (
        <div className="flex justify-end gap-1">
          <Button
            size="sm"
            variant="ghost"
            icon={FileText}
            onClick={(e) => {
              e.stopPropagation();
              go(`statement/${c.id}`);
            }}
            aria-label={`Report for ${c.name}`}
          >
            <span className="hidden xl:inline">Report</span>
          </Button>
          {can("master_data.customers.update") && (
            <Button
              size="sm"
              variant="ghost"
              icon={Pencil}
              onClick={(e) => {
                e.stopPropagation();
                setEditing(c);
                setFormOpen(true);
              }}
              aria-label={`Edit ${c.name}`}
            >
              <span className="hidden xl:inline">Edit</span>
            </Button>
          )}
        </div>
      ),
    },
  ];

  const exportCsv = () =>
    downloadCsv(
      "customers.csv",
      ["Code", "Name", "Category", "Contact", "Phone", "Email", "City", "Credit allowed", "Credit limit", "Credit days", ...(showOutstanding ? ["Outstanding"] : []), "Status"],
      rows.map((c) => [
        c.code,
        c.name,
        c.category?.name ?? "",
        contactOf(c),
        c.phone ?? "",
        c.email ?? "",
        cityOf(c),
        c.credit.is_credit_allowed ? "Yes" : "No",
        c.credit.credit_limit,
        c.credit.credit_days,
        ...(showOutstanding ? [(outstanding.get(c.id) ?? 0).toFixed(2)] : []),
        c.status,
      ]),
    );

  const toggleStatus = async () => {
    if (!viewing) return;
    const action = viewing.status === "active" ? "deactivate" : "activate";
    setBusy(true);
    try {
      await api.post(`${PATHS.customers}/${viewing.id}/${action}`);
      invalidate(PATHS.customers);
      toast.success(action === "activate" ? "Customer activated" : "Customer deactivated", viewing.name);
    } catch (err) {
      toast.error("Status not changed", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirmStatus(false);
    }
  };

  const viewOutstanding = viewing ? outstanding.get(viewing.id) ?? 0 : 0;
  const viewLimit = viewing ? num(viewing.credit.credit_limit) : 0;

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Master Data" }, { label: "Customers" }]}
        title="Customers"
        description="Customer accounts, contacts and credit terms."
        actions={
          <>
            <ButtonLink href="/customers/map" icon={MapPin}>
              Map
            </ButtonLink>
            <Button icon={Download} onClick={exportCsv} disabled={!rows.length}>
              Export CSV
            </Button>
            {can("master_data.customers.create") && (
              <Button icon={FileUp} onClick={() => setImportOpen(true)}>
                Import Excel
              </Button>
            )}
            {can("master_data.customers.create") && (
              <Button
                variant="primary"
                icon={Plus}
                onClick={() => {
                  setEditing(null);
                  setFormOpen(true);
                }}
              >
                Add customer
              </Button>
            )}
          </>
        }
      />

      <QueryGate query={customers}>
        <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
          <StatCard label="Total customers" value={int(all.length)} icon={Users} note={`${all.filter((c) => c.status === "active").length} active`} />
          <StatCard label="Credit customers" value={int(all.filter((c) => c.credit.is_credit_allowed).length)} icon={CreditCard} tone="info" note="Credit sales allowed" />
          <StatCard
            label="Total outstanding"
            value={showOutstanding ? moneyShort(totalOutstanding) : "—"}
            icon={Wallet}
            tone="warning"
            note={showOutstanding ? "Unpaid posted invoices" : "Needs receivables report access"}
          />
          <StatCard
            label="Over credit limit"
            value={showOutstanding ? int(overLimit) : "—"}
            icon={UserCheck}
            tone={overLimit ? "danger" : "success"}
            note={overLimit ? "Review before new credit sales" : "All within limits"}
          />
        </div>

        <Card>
          <Toolbar right={<span className="tnum">{rows.length} of {all.length} customers</span>}>
            <SearchInput value={q} onChange={setQ} placeholder="Search name, code, phone, city…" className="sm:w-72" label="Search customers" />
            <Select aria-label="Filter by category" value={category} onChange={(e) => setCategory(e.target.value)} className="sm:w-40">
              <option value="">All categories</option>
              {categories.data?.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
            <Select aria-label="Filter by route" value={route} onChange={(e) => setRoute(e.target.value)} className="sm:w-48">
              <option value="">All routes</option>
              <option value="none">No route</option>
              {salesRoutes.data?.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.name}
                </option>
              ))}
            </Select>
            <Select aria-label="Filter by payment terms" value={terms} onChange={(e) => setTerms(e.target.value)} className="sm:w-36">
              <option value="">All terms</option>
              <option value="credit">Credit allowed</option>
              <option value="cash">Cash only</option>
            </Select>
            <Select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className="sm:w-32">
              <option value="">Any status</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </Select>
            {filtersOn && (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setQ("");
                  setCategory("");
                  setRoute("");
                  setStatus("");
                  setTerms("");
                }}
              >
                Clear filters
              </Button>
            )}
          </Toolbar>
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(c) => c.id}
            onRowClick={(c) => setViewId(c.id)}
            initialSort={{ key: "name", dir: "asc" }}
            caption="Customers"
            empty={
              <EmptyState
                icon={Users}
                title={filtersOn ? "No customers match these filters" : "No customers yet"}
                description={filtersOn ? "Try a different search term or clear the filters." : "Add your first customer to start invoicing."}
              />
            }
          />
        </Card>
      </QueryGate>

      <CustomerFormDialog open={formOpen} customer={editing} onClose={() => setFormOpen(false)} onSaved={(c) => !editing && setViewId(c.id)} />
      <ImportDialog
        open={importOpen}
        onClose={() => setImportOpen(false)}
        title="Import customers"
        entity="customers"
        path={PATHS.customers}
        columns={IMPORT_COLUMNS}
        notes={IMPORT_NOTES}
        onImported={() => invalidate(PATHS.customers)}
      />

      <Drawer
        open={!!viewing}
        onClose={() => setViewId(null)}
        subtitle={viewing?.code}
        title={viewing?.name}
        badges={
          viewing && (
            <>
              <StatusBadge status={viewing.status} />
              {viewing.category && <Badge>{viewing.category.name}</Badge>}
              <Badge tone="info">{viewing.credit.is_credit_allowed ? "Credit" : "Cash only"}</Badge>
            </>
          )
        }
        footer={
          viewing &&
          can("master_data.customers.update") && (
            <>
              <Button icon={Power} className="mr-auto" onClick={() => setConfirmStatus(true)}>
                {viewing.status === "active" ? "Deactivate" : "Activate"}
              </Button>
              <Button
                variant="primary"
                icon={Pencil}
                onClick={() => {
                  setEditing(viewing);
                  setFormOpen(true);
                }}
              >
                Edit
              </Button>
            </>
          )
        }
      >
        {viewing && (
          <div className="space-y-6">
            <section>
              <h3 className="eyebrow mb-2">Credit position</h3>
              <div className="rounded-lg border border-border bg-surface-2/60 p-4">
                <div className="flex items-end justify-between gap-4">
                  <div>
                    <div className="text-[12px] text-fg-muted">Outstanding balance</div>
                    <div className={`font-display text-2xl font-semibold tnum ${viewing.credit.is_credit_allowed && viewOutstanding > viewLimit ? "text-danger" : "text-fg"}`}>
                      {showOutstanding ? money(viewOutstanding) : "—"}
                    </div>
                  </div>
                  <div className="text-right text-[12px] text-fg-muted">
                    Limit <span className="font-medium text-fg tnum">{viewing.credit.is_credit_allowed ? money(viewLimit) : "Cash only"}</span>
                  </div>
                </div>
                {showOutstanding && viewing.credit.is_credit_allowed && viewLimit > 0 && (
                  <>
                    <div className="mt-3">
                      <Meter
                        value={viewOutstanding}
                        max={viewLimit}
                        tone={viewOutstanding > viewLimit ? "danger" : viewOutstanding / viewLimit > 0.8 ? "warning" : "accent"}
                        label="Credit used"
                      />
                    </div>
                    <div className="mt-2 flex justify-between text-[12px] text-fg-muted">
                      <span>{Math.round((viewOutstanding / viewLimit) * 100)}% used</span>
                      <span className="tnum">Available {money(Math.max(0, viewLimit - viewOutstanding))}</span>
                    </div>
                  </>
                )}
              </div>
              <DetailList
                className="mt-2"
                items={[
                  ["Credit days", viewing.credit.is_credit_allowed ? `${viewing.credit.credit_days} days` : "—"],
                  ["Payment term", viewing.credit.payment_term?.name ?? "—"],
                  ["Price list", viewing.price_list?.name ?? "Default"],
                ]}
              />
            </section>

            <section>
              <h3 className="eyebrow mb-1">Contact</h3>
              <DetailList
                items={[
                  ["Contact person", contactOf(viewing) || "—"],
                  ["Phone", <span key="p" className="tnum">{viewing.phone || "—"}</span>],
                  ["E-mail", viewing.email || "—"],
                  ["Address", [viewing.addresses?.[0]?.line1, cityOf(viewing)].filter(Boolean).join(", ") || "—"],
                  [
                    "Location",
                    locationOf(viewing) ? (
                      <Link key="l" href={`/customers/map#${viewing.id}`} className="inline-flex items-center gap-1 font-medium text-accent hover:underline">
                        <MapPin className="size-3.5" aria-hidden /> Show on map
                      </Link>
                    ) : (
                      "Not marked"
                    ),
                  ],
                  ["Branch", viewing.branch?.name ?? "—"],
                  ["Sales rep", viewing.sales_representative?.name ?? "Not assigned"],
                  ["Customer since", date(viewing.created_at)],
                ]}
              />
              {viewing.notes && <p className="mt-2 rounded-lg bg-surface-2 p-3 text-[13px] text-fg-muted">{viewing.notes}</p>}
            </section>

            {can("sales.invoices.view") && (
              <section>
                <div className="mb-2 flex items-center justify-between">
                  <h3 className="eyebrow">Recent invoices</h3>
                  {viewing.status === "active" && can("sales.invoices.create") && (
                    <Link href={`/sales/invoices#new/${viewing.id}`} className="inline-flex items-center gap-1 text-[13px] font-medium text-accent hover:underline">
                      <Receipt className="size-3.5" /> New invoice
                    </Link>
                  )}
                </div>
                {recent.loading ? (
                  <p className="p-4 text-center text-[13px] text-fg-muted">Loading invoices…</p>
                ) : !recent.data?.length ? (
                  <p className="rounded-lg border border-dashed border-border p-4 text-center text-[13px] text-fg-muted">No invoices for this customer yet.</p>
                ) : (
                  <ul className="divide-y divide-border rounded-lg border border-border">
                    {recent.data.map((i) => (
                      <li key={i.id}>
                        <Link href={`/sales/invoices#view/${i.id}`} className="flex items-center justify-between gap-3 px-3 py-2.5 text-[13px] hover:bg-surface-2">
                          <div>
                            <div className="font-mono text-[12px] text-fg">{i.invoice_number}</div>
                            <div className="text-[12px] text-fg-muted">
                              {date(i.invoice_date)} · {i.sale_type === "cash" ? "Cash" : "Credit"}
                            </div>
                          </div>
                          <div className="text-right">
                            <div className="tnum font-medium">{amount(num(i.grand_total))}</div>
                            {i.status !== "posted" ? (
                              <StatusBadge status={i.status} />
                            ) : num(i.balance_due) > 0 ? (
                              <span className="text-[12px] text-warning">Due {amount(num(i.balance_due))}</span>
                            ) : (
                              <span className="text-[12px] text-fg-subtle">Settled</span>
                            )}
                          </div>
                        </Link>
                      </li>
                    ))}
                  </ul>
                )}
              </section>
            )}
          </div>
        )}
      </Drawer>

      <ConfirmDialog
        open={confirmStatus && !!viewing}
        onCancel={() => setConfirmStatus(false)}
        onConfirm={() => void toggleStatus()}
        title={viewing?.status === "active" ? "Deactivate customer?" : "Activate customer?"}
        confirmLabel={busy ? "Working…" : viewing?.status === "active" ? "Deactivate" : "Activate"}
        message={
          viewing?.status === "active"
            ? "Inactive customers stay in reports and history but cannot be selected on new invoices."
            : "The customer will be available again for new invoices."
        }
      />
    </>
  );
}
