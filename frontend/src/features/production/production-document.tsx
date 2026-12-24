"use client";

import { ArrowLeft, Ban, Info, Pencil, Printer, Send } from "lucide-react";
import { useState } from "react";
import { CancelDialog } from "@/components/erp/cancel-dialog";
import { DocumentSheet, TotalsTable } from "@/components/erp/document";
import { StatusBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/overlay";
import { PageHeader } from "@/components/ui/page";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";
import { PATHS, useIssuer, useWarehouses } from "@/lib/api/resources";
import type { ProductionEntry } from "@/lib/api/types";
import { amount, date, dateTime, money, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";

export function ProductionDocument({ entry, onBack, onEdit }: { entry: ProductionEntry; onBack: () => void; onEdit: () => void }) {
  const toast = useToast();
  const { can } = useSession();
  const issuer = useIssuer();
  const warehouses = useWarehouses();
  const [confirm, setConfirm] = useState<null | "post" | "cancel">(null);
  const [busy, setBusy] = useState(false);

  const warehouse = warehouses.data?.find((w) => w.id === entry.warehouse?.id);
  const draft = entry.status === "draft";
  const items = entry.items ?? [];
  const total = num(entry.total_cost);
  const priceLists = [...new Map(items.flatMap((l) => l.prices.map((x) => [x.price_list.id, x.price_list] as const))).values()];

  const run = async (action: "post" | "cancel", body?: object) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.productionEntries}/${entry.id}/${action}`, body);
      invalidate(PATHS.productionEntries, ...(action === "post" ? [PATHS.balances, PATHS.movements] : []));
      if (action === "post") toast.success("Production posted", `${entry.entry_number}: stock added to ${entry.warehouse?.name ?? "the store"}.`);
      else toast.success("Production entry cancelled", entry.entry_number);
    } catch (err) {
      toast.error(action === "post" ? "Entry not posted" : "Entry not cancelled", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirm(null);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Production" }, { label: "Production Entries", href: "/production" }, { label: entry.entry_number }]}
        title={entry.entry_number}
        description={`Received into ${entry.warehouse?.name ?? "store"}`}
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={onBack}>
              Back
            </Button>
            {draft && can("production.create") && (
              <>
                <Button variant="ghost" icon={Ban} className="text-danger hover:text-danger" onClick={() => setConfirm("cancel")}>
                  Cancel draft
                </Button>
                <Button icon={Pencil} onClick={onEdit}>
                  Edit
                </Button>
              </>
            )}
            <Button icon={Printer} onClick={() => window.print()}>
              Print
            </Button>
            {draft && can("production.post") && (
              <Button variant="primary" icon={Send} loading={busy && confirm === "post"} onClick={() => setConfirm("post")}>
                Post entry
              </Button>
            )}
          </>
        }
      />

      {draft && (
        <Notice tone="warning" icon={Info} title="Draft: stock not yet updated" className="no-print mb-4">
          Post this entry to add the quantities made to {entry.warehouse?.name}.
        </Notice>
      )}
      {entry.status === "posted" && (
        <Notice tone="success" icon={Info} title={`Posted ${dateTime(entry.posted_at)}`} className="no-print mb-4">
          Stock was added to {entry.warehouse?.name} and the cost booked to inventory against work in progress. Posted entries are read-only.
        </Notice>
      )}
      {entry.status === "cancelled" && (
        <Notice tone="danger" icon={Info} title="Cancelled" className="no-print mb-4">
          This draft was cancelled before posting. It never affected stock.
        </Notice>
      )}

      <DocumentSheet
        issuer={issuer}
        docTitle="Production Entry"
        docNumber={entry.entry_number}
        status={<StatusBadge status={entry.status} />}
        parties={[{ title: "Received into", lines: [entry.warehouse?.name ?? "—", warehouse?.address ?? "", warehouse?.branch?.name ?? ""] }]}
        meta={[
          ["Production date", date(entry.production_date)],
          ["Batch ref.", entry.batch_reference || "—"],
          ["Lines", String(items.length)],
          ["Created", dateTime(entry.created_at)],
        ]}
        notes={entry.notes ?? undefined}
        totals={<TotalsTable rows={[{ label: "Total cost", value: total, strong: true }]} />}
        signatures={["Produced by", "Checked by", "Authorised by"]}
        footerNote="Materials consumed are not recorded on this entry."
      >
        <div className="relative overflow-x-auto">
          <table className="w-full min-w-[560px] text-[13px]">
            <thead>
              <tr className="border-b border-fg text-left text-[11px] font-semibold uppercase tracking-wider">
                <th className="py-2 pr-2">#</th>
                <th className="py-2 pr-2">Item</th>
                <th className="py-2 pr-2 text-right">Qty</th>
                <th className="py-2 pr-2 text-right">Unit cost</th>
                {priceLists.map((list) => (
                  <th key={list.id} className="py-2 pr-2 text-right">
                    {list.name} price
                  </th>
                ))}
                <th className="py-2 text-right">Amount</th>
              </tr>
            </thead>
            <tbody>
              {items.map((l) => (
                <tr key={l.line_number} className="border-b border-border">
                  <td className="py-2 pr-2 text-fg-subtle tnum">{l.line_number}</td>
                  <td className="py-2 pr-2">
                    <div className="font-medium">{l.product.name}</div>
                    <div className="font-mono text-[11px] text-fg-subtle">{l.product.code}</div>
                  </td>
                  <td className="py-2 pr-2 text-right tnum">
                    {qty(num(l.quantity))} <span className="text-fg-subtle">{l.unit.code}</span>
                  </td>
                  <td className="py-2 pr-2 text-right tnum">{amount(num(l.unit_cost))}</td>
                  {priceLists.map((list) => {
                    const price = l.prices.find((x) => x.price_list.id === list.id);
                    return (
                      <td key={list.id} className="py-2 pr-2 text-right tnum">
                        {price ? amount(num(price.price)) : "—"}
                      </td>
                    );
                  })}
                  <td className="py-2 text-right font-medium tnum">{amount(num(l.total_cost))}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </DocumentSheet>

      <ConfirmDialog
        open={confirm === "post"}
        onCancel={() => setConfirm(null)}
        onConfirm={() => void run("post")}
        title="Post this production entry?"
        confirmLabel="Post entry"
        message={
          <>
            {items.length} line{items.length === 1 ? "" : "s"} costing <strong className="text-fg">{money(total)}</strong> will be added to {entry.warehouse?.name} stock. A
            posted entry cannot be edited or cancelled.
          </>
        }
      />
      <CancelDialog
        open={confirm === "cancel"}
        busy={busy}
        title="Cancel draft production entry?"
        message="The draft is kept for the record but can no longer be edited or posted. No stock is affected."
        onCancel={() => setConfirm(null)}
        onConfirm={(reason) => void run("cancel", { reason })}
      />
    </>
  );
}
