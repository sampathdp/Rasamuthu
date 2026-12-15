"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Field, Input, Select, Textarea, Toggle } from "@/components/ui/form";
import { Dialog } from "@/components/ui/overlay";
import { useToast } from "@/components/ui/toast";
import { ApiError, api, errorMessage } from "@/lib/api/client";
import { invalidate } from "@/lib/api/query";

export interface MasterField {
  key: string;
  label: string;
  type?: "text" | "number" | "date" | "email" | "password" | "textarea" | "select" | "checkbox";
  required?: boolean;
  /** For type "select". */
  options?: { value: string; label: string }[];
  /** Leave the field out of the request when empty, for columns that cannot be null. */
  omitEmpty?: boolean;
  /** Span both grid columns. */
  wide?: boolean;
  hint?: string;
  /** A code the ERP generates: hidden when creating, shown read-only when editing, never sent. */
  autoCode?: boolean;
  /** Only on the create dialog: hidden and never sent when editing. */
  createOnly?: boolean;
}

export type MasterValues = Record<string, string | boolean>;

/** Sets body["a.b"] as body.a.b, so a dotted field key becomes a nested object. */
function setPath(body: Record<string, unknown>, key: string, value: unknown) {
  const parts = key.split(".");
  let node = body;
  for (const part of parts.slice(0, -1)) {
    node[part] = (node[part] as Record<string, unknown> | undefined) ?? {};
    node = node[part] as Record<string, unknown>;
  }
  node[parts[parts.length - 1]] = value;
}

/** The request body: trimmed text, numbers as numbers, empty values as null (or left out). */
function toBody(fields: MasterField[], v: MasterValues, editing: boolean) {
  const body: Record<string, unknown> = {};
  for (const f of fields) {
    if (f.autoCode || (f.createOnly && editing)) continue;
    const raw = v[f.key];
    if (f.type === "checkbox") {
      setPath(body, f.key, Boolean(raw));
      continue;
    }
    const s = typeof raw === "string" ? raw.trim() : "";
    if (!s) {
      if (!f.omitEmpty) setPath(body, f.key, null);
      continue;
    }
    setPath(body, f.key, f.type === "number" ? Number(s) : s);
  }
  return body;
}

/** Create or edit dialog for a master record, driven by a field list. */
export function MasterFormDialog({
  noun,
  path,
  fields,
  initial,
  editId,
  onClose,
}: {
  noun: string;
  path: string;
  fields: MasterField[];
  initial: MasterValues;
  /** Public id of the record being edited; omit to create. */
  editId?: string;
  onClose: () => void;
}) {
  const toast = useToast();
  const [v, setV] = useState<MasterValues>(() => {
    const out: MasterValues = {};
    for (const f of fields) out[f.key] = initial[f.key] ?? (f.type === "checkbox" ? false : "");
    return out;
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (k: string, val: string | boolean) => setV((prev) => ({ ...prev, [k]: val }));

  const save = async () => {
    const e: Record<string, string> = {};
    for (const f of fields) {
      if (f.autoCode || (f.createOnly && editId)) continue;
      if (f.required && f.type !== "checkbox" && !String(v[f.key] ?? "").trim()) e[f.key] = `Enter the ${f.label.toLowerCase()}.`;
    }
    setErrors(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      const body = toBody(fields, v, Boolean(editId));
      if (editId) await api.patch(`${path}/${editId}`, body);
      else await api.post(path, body);
      invalidate(path);
      toast.success(editId ? `${noun} saved` : `${noun} created`, String(v.name ?? v.code ?? ""));
      onClose();
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.fieldErrors);
      toast.error(editId ? `${noun} not saved` : `${noun} not created`, errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      size="lg"
      onClose={onClose}
      title={editId ? `Edit ${noun.toLowerCase()}` : `New ${noun.toLowerCase()}`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" loading={busy} onClick={() => void save()}>
            {editId ? "Save changes" : `Create ${noun.toLowerCase()}`}
          </Button>
        </>
      }
    >
      <div className="@container">
        <div className="grid grid-cols-1 gap-x-4 gap-y-5 @md:grid-cols-2">
          {fields.map((f) => {
            const value = v[f.key];
            if (f.createOnly && editId) return null;
            if (f.autoCode) {
              if (!editId) return null;
              return (
                <Field key={f.key} label={f.label} hint="Assigned by the ERP.">
                  {(p) => <Input {...p} value={typeof value === "string" ? value : ""} readOnly disabled className="font-mono" />}
                </Field>
              );
            }
            if (f.type === "checkbox") {
              return (
                <Toggle key={f.key} className="col-span-full" checked={Boolean(value)} onChange={(c) => set(f.key, c)} label={f.label} description={f.hint} />
              );
            }
            const text = typeof value === "string" ? value : "";
            return (
              <Field key={f.key} label={f.label} required={f.required} error={errors[f.key]} hint={f.hint} span={f.wide || f.type === "textarea" ? "full" : undefined}>
                {(p) =>
                  f.type === "select" ? (
                    <Select {...p} value={text} onChange={(e) => set(f.key, e.target.value)} invalid={!!errors[f.key]}>
                      <option value="">{f.required ? "Select…" : "None"}</option>
                      {(f.options ?? []).map((o) => (
                        <option key={o.value} value={o.value}>
                          {o.label}
                        </option>
                      ))}
                    </Select>
                  ) : f.type === "textarea" ? (
                    <Textarea {...p} value={text} onChange={(e) => set(f.key, e.target.value)} invalid={!!errors[f.key]} />
                  ) : (
                    <Input
                      {...p}
                      type={f.type ?? "text"}
                      step={f.type === "number" ? "any" : undefined}
                      value={text}
                      onChange={(e) => set(f.key, e.target.value)}
                      invalid={!!errors[f.key]}
                    />
                  )
                }
              </Field>
            );
          })}
        </div>
      </div>
    </Dialog>
  );
}
