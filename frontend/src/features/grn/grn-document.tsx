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
import { PATHS, useIssuer, useSuppliers, useWarehouses } from "@/lib/api/resources";
import type { GoodsReceivedNote } from "@/lib/api/types";
import { amount, date, dateTime, money, num, qty } from "@/lib/format";
import { useSession } from "@/lib/session";

export function GrnDocument({ grn, onBack, onEdit }: { grn: GoodsReceivedNote; onBack: () => void; onEdit: () => void }) {
  const toast = useToast();
  const { can } = useSession();
  const issuer = useIssuer();
  const suppliers = useSuppliers();
  const warehouses = useWarehouses();
  const [confirm, setConfirm] = useState<null | "post" | "cancel">(null);
  const [busy, setBusy] = useState(false);

  const supplier = suppliers.data?.find((s) => s.id === grn.supplier?.id);
  const warehouse = warehouses.data?.find((w) => w.id === grn.warehouse?.id);
  const address = supplier?.addresses?.[0];
  const draft = grn.status === "draft";
  const items = grn.items ?? [];
  const total = num(grn.total_cost);

  const run = async (action: "post" | "cancel", body?: object) => {
    setBusy(true);
    try {
      await api.post(`${PATHS.grns}/${grn.id}/${action}`, body);
      invalidate(PATHS.grns, ...(action === "post" ? [PATHS.balances, PATHS.movements] : []));
      if (action === "post") toast.success("GRN posted", `${grn.grn_number}: stock added to ${grn.warehouse?.name ?? "the warehouse"}.`);
      else toast.success("GRN cancelled", grn.grn_number);
    } catch (err) {
      toast.error(action === "post" ? "GRN not posted" : "GRN not cancelled", errorMessage(err));
    } finally {
      setBusy(false);
      setConfirm(null);
    }
  };

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Purchasing" }, { label: "Goods Received Notes", href: "/purchasing/grn" }, { label: grn.grn_number }]}
        title={grn.grn_number}
        description={`${grn.supplier?.name ?? "Supplier"} → ${grn.warehouse?.name ?? "Warehouse"}`}
        actions={
          <>
            <Button variant="ghost" icon={ArrowLeft} onClick={onBack}>
              Back
            </Button>
            {draft && can("purchasing.create") && (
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
            {draft && can("purchasing.post") && (
              <Button variant="primary" icon={Send} loading={busy && confirm === "post"} onClick={() => setConfirm("post")}>
                Post GRN
              </Button>
            )}
          </>
        }
      />

      {draft && (
        <Notice tone="warning" icon={Info} title="Draft: stock not yet updated" className="no-print mb-4">
          Post this GRN to add the received quantities to {grn.warehouse?.name}.
        </Notice>
      )}
      {grn.status === "posted" && (
        <Notice tone="success" icon={Info} title={`Posted ${dateTime(grn.posted_at)}`} className="no-print mb-4">
          Stock was added to {grn.warehouse?.name} and the cost booked to inventory. Posted GRNs are read-only.
        </Notice>
      )}
      {grn.status === "cancelled" && (
        <Notice tone="danger" icon={Info} title="Cancelled" className="no-print mb-4">
          This draft was cancelled before posting. It never affected stock.
        </Notice>
      )}

      <DocumentSheet
        issuer={issuer}
        docTitle="Goods Received Note"
        docNumber={grn.grn_number}
        status={<StatusBadge status={grn.status} />}
        parties={[
          {
            title: "Supplier",
            lines: [grn.supplier?.name ?? "—", address?.line1 ?? "", address?.city ?? "", supplier?.phone ? `Tel ${supplier.phone}` : ""],
          },
          { title: "Received at", lines: [grn.warehouse?.name ?? "—", warehouse?.address ?? "", warehouse?.branch?.name ?? ""] },
        ]}
        meta={[
          ["GRN date", date(grn.received_date)],
          ["Supplier ref.", grn.supplier_delivery_reference || "—"],
          ["Lines", String(items.length)],
          ["Created", dateTime(grn.created_at)],
        ]}
        notes={grn.notes ?? undefined}
        totals={<TotalsTable rows={[{ label: "Total cost", value: total, strong: true }]} />}
        signatures={["Received by", "Checked by", "Authorised by"]}
        footerNote="Costs exclude tax. Input tax is recorded against the supplier invoice."
      >
        <div className="relative overflow-x-auto">
          <table className="w-full min-w-[560px] text-[13px]">
            <thead>
              <tr className="border-b border-fg text-left text-[11px] font-semibold uppercase tracking-wider">
                <th className="py-2 pr-2">#</th>
                <th className="py-2 pr-2">Item</th>
                <th className="py-2 pr-2 text-right">Qty</th>
                <th className="py-2 pr-2 text-right">Unit cost</th>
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
        title="Post this GRN?"
        confirmLabel="Post GRN"
        message={
          <>
            {items.length} line{items.length === 1 ? "" : "s"} costing <strong className="text-fg">{money(total)}</strong> will be added to {grn.warehouse?.name} stock. A
            posted GRN cannot be edited or cancelled.
          </>
        }
      />
      <CancelDialog
        open={confirm === "cancel"}
        busy={busy}
        title="Cancel draft GRN?"
        message="The draft is kept for the record but can no longer be edited or posted. No stock is affected."
        onCancel={() => setConfirm(null)}
        onConfirm={(reason) => void run("cancel", { reason })}
      />
    </>
  );
}
