"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Field, Textarea } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";

/** Asks for the reason the server records when a document is cancelled or reversed. */
export function CancelDialog({
  open,
  title,
  message,
  busy,
  confirmLabel = "Cancel document",
  onCancel,
  onConfirm,
}: {
  open: boolean;
  title: string;
  message: string;
  busy?: boolean;
  confirmLabel?: string;
  onCancel: () => void;
  onConfirm: (reason: string) => void;
}) {
  const [reason, setReason] = useState("");
  const [touched, setTouched] = useState(false);
  const error = touched && !reason.trim() ? "Enter a reason." : undefined;

  const close = () => {
    setReason("");
    setTouched(false);
    onCancel();
  };

  return (
    <Dialog
      open={open}
      onClose={close}
      title={title}
      description={message}
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={close} disabled={busy}>
            Keep document
          </Button>
          <Button
            variant="danger"
            loading={busy}
            onClick={() => {
              setTouched(true);
              if (reason.trim()) onConfirm(reason.trim());
            }}
          >
            {confirmLabel}
          </Button>
        </>
      }
    >
      <Field label="Reason" required error={error} hint="Kept in the audit log.">
        {(p) => <Textarea {...p} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} invalid={!!error} />}
      </Field>
    </Dialog>
  );
}
