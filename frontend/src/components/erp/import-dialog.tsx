"use client";

import { AlertTriangle, CheckCircle2, FileSpreadsheet, FileUp, Upload } from "lucide-react";
import { useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/overlay";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { api, ApiError, errorMessage } from "@/lib/api/client";
import { cn } from "@/lib/cn";
import { downloadXlsx, readSpreadsheet, type Sheet } from "@/lib/spreadsheet";

export interface ImportColumn {
  /** Header as written in the template; the API matches headers case- and space-insensitively. */
  header: string;
  required?: boolean;
  example?: string;
  note?: string;
}

interface RowError {
  row: number;
  errors: string[];
}

interface ImportResult {
  total: number;
  created: number;
  updated: number;
}

/** Same rule as the API: "Branch Code" → "branch_code". */
const headerKey = (h: string) => h.trim().toLowerCase().replace(/[^a-z0-9]+/g, "_").replace(/^_|_$/g, "");

const MAX_ROWS = 1000;

/**
 * Import master data from an Excel (.xlsx) or CSV file. The file is read in the browser and
 * sent as JSON rows; the API validates every row and writes all of them or none.
 */
export function ImportDialog({
  open,
  onClose,
  title,
  entity,
  path,
  columns,
  notes,
  onImported,
  description = "Upload an Excel (.xlsx) or CSV file with one row per record. Rows whose code already exists update that record.",
  url,
  body,
  templateRows,
}: {
  open: boolean;
  onClose: () => void;
  title: string;
  /** Plural noun for messages, e.g. "customers". */
  entity: string;
  /** API collection path; rows are posted to `${path}/import`. */
  path: string;
  columns: ImportColumn[];
  notes?: string[];
  /** Receives the response data of a successful import. */
  onImported: (data: unknown) => void;
  description?: string;
  /** Endpoint for imports that are not `${path}/import`. Such an import reports its own success. */
  url?: string;
  /** Fields sent with the rows. */
  body?: Record<string, unknown>;
  /** Template rows in column order; the default is one example row. */
  templateRows?: string[][];
}) {
  const toast = useToast();
  const inputRef = useRef<HTMLInputElement>(null);
  const [fileName, setFileName] = useState("");
  const [sheet, setSheet] = useState<Sheet | null>(null);
  const [readError, setReadError] = useState("");
  const [rowErrors, setRowErrors] = useState<RowError[]>([]);
  const [submitError, setSubmitError] = useState("");
  const [busy, setBusy] = useState(false);

  const reset = () => {
    setFileName("");
    setSheet(null);
    setReadError("");
    setRowErrors([]);
    setSubmitError("");
    if (inputRef.current) inputRef.current.value = "";
  };

  const close = () => {
    if (busy) return;
    reset();
    onClose();
  };

  const pick = async (file: File | undefined) => {
    reset();
    if (!file) return;
    setFileName(file.name);
    try {
      const parsed = await readSpreadsheet(file);
      if (!parsed.rows.length) throw new Error("The file has no data rows below the header row.");
      if (parsed.rows.length > MAX_ROWS) throw new Error(`The file has ${parsed.rows.length} rows; import at most ${MAX_ROWS} at a time.`);
      setSheet(parsed);
    } catch (err) {
      setReadError(errorMessage(err));
    }
  };

  const present = new Set(sheet?.headers.map(headerKey) ?? []);
  const missing = sheet ? columns.filter((c) => c.required && !present.has(headerKey(c.header))).map((c) => c.header) : [];
  const known = new Set(columns.map((c) => headerKey(c.header)));
  const ignored = sheet ? sheet.headers.filter((h) => !known.has(headerKey(h))) : [];
  const previewHeaders = sheet ? sheet.headers.filter((h) => known.has(headerKey(h))).slice(0, 6) : [];

  const submit = async () => {
    if (!sheet) return;
    setBusy(true);
    setRowErrors([]);
    setSubmitError("");
    try {
      const res = await api.post<{ data: ImportResult }>(url ?? `${path}/import`, { ...body, rows: sheet.rows.map((r) => r.values) });
      if (!url) toast.success(`${entity[0].toUpperCase()}${entity.slice(1)} imported`, `${res.data.created} created, ${res.data.updated} updated.`);
      onImported(res.data);
      reset();
      onClose();
    } catch (err) {
      if (err instanceof ApiError && err.code === "IMPORT_FAILED") {
        const rows = (err.details.rows as RowError[] | undefined) ?? [];
        // The API numbers rows as if they started on line 2; map back to the sheet's own row numbers.
        setRowErrors(rows.map((r) => ({ ...r, row: sheet.rows[r.row - 2]?.rowNumber ?? r.row })));
        setSubmitError(err.message);
      } else if (err instanceof ApiError && err.code === "VALIDATION_FAILED") {
        setSubmitError(Object.values(err.fieldErrors)[0] ?? err.message);
      } else {
        setSubmitError(errorMessage(err));
      }
    } finally {
      setBusy(false);
    }
  };

  const downloadTemplate = () =>
    downloadXlsx(
      `${entity}-import-template.xlsx`,
      entity,
      columns.map((c) => c.header),
      templateRows ?? [columns.map((c) => c.example ?? "")],
    );

  return (
    <Dialog
      open={open}
      onClose={close}
      title={title}
      description={description}
      size="lg"
      footer={
        <>
          <Button icon={FileSpreadsheet} className="sm:mr-auto" onClick={downloadTemplate}>
            Download template
          </Button>
          <Button onClick={close} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" icon={Upload} loading={busy} disabled={!sheet || missing.length > 0 || busy} onClick={() => void submit()}>
            {sheet ? `Import ${sheet.rows.length} ${sheet.rows.length === 1 ? "row" : "rows"}` : "Import"}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <label
          className={cn(
            "flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed border-border-strong px-4 py-7 text-center transition-colors hover:border-accent hover:bg-accent-soft/40",
            busy && "pointer-events-none opacity-60",
          )}
          onDragOver={(e) => e.preventDefault()}
          onDrop={(e) => {
            e.preventDefault();
            void pick(e.dataTransfer.files[0]);
          }}
        >
          <FileUp className="size-7 text-fg-subtle" aria-hidden />
          <span className="text-[14px] font-medium text-fg">{fileName || "Choose a file or drop it here"}</span>
          <span className="text-[12px] text-fg-muted">.xlsx or .csv · first worksheet · header in the first row · up to {MAX_ROWS} rows</span>
          <input
            ref={inputRef}
            type="file"
            accept=".xlsx,.xlsm,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
            className="sr-only"
            onChange={(e) => void pick(e.target.files?.[0])}
          />
        </label>

        {readError && (
          <Notice tone="danger" icon={AlertTriangle} title="File could not be read">
            {readError}
          </Notice>
        )}

        {sheet && missing.length > 0 && (
          <Notice tone="danger" icon={AlertTriangle} title="Required columns missing">
            Add these columns to the header row: {missing.join(", ")}.
          </Notice>
        )}

        {sheet && missing.length === 0 && !submitError && (
          <Notice tone="success" icon={CheckCircle2} title={`${sheet.rows.length} rows ready to import`}>
            {ignored.length > 0 ? `Columns not used: ${ignored.join(", ")}.` : "All columns recognised."}
          </Notice>
        )}

        {submitError && (
          <Notice tone="danger" icon={AlertTriangle} title="Nothing was imported">
            {submitError}
          </Notice>
        )}

        {rowErrors.length > 0 && (
          <div className="scrollbar-thin max-h-60 overflow-y-auto rounded-lg border border-border">
            <table className="w-full text-[13px]">
              <thead className="sticky top-0 bg-surface-2 text-left text-[12px] text-fg-muted">
                <tr>
                  <th className="w-20 px-3 py-2 font-medium">Row</th>
                  <th className="px-3 py-2 font-medium">Problem</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {rowErrors.map((r) => (
                  <tr key={r.row}>
                    <td className="tnum px-3 py-2 align-top text-fg-muted">{r.row}</td>
                    <td className="px-3 py-2 text-danger">{r.errors.join(" ")}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {sheet && previewHeaders.length > 0 && rowErrors.length === 0 && (
          <div>
            <h3 className="eyebrow mb-2">Preview (first 5 rows)</h3>
            <div className="scrollbar-thin overflow-x-auto rounded-lg border border-border">
              <table className="w-full text-[13px]">
                <thead className="bg-surface-2 text-left text-[12px] text-fg-muted">
                  <tr>
                    <th className="px-3 py-2 font-medium">Row</th>
                    {previewHeaders.map((h) => (
                      <th key={h} className="whitespace-nowrap px-3 py-2 font-medium">
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {sheet.rows.slice(0, 5).map((r) => (
                    <tr key={r.rowNumber}>
                      <td className="tnum px-3 py-2 text-fg-muted">{r.rowNumber}</td>
                      {previewHeaders.map((h) => (
                        <td key={h} className="max-w-[200px] truncate px-3 py-2">
                          {r.values[h]}
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {!sheet && (
          <div>
            <h3 className="eyebrow mb-2">Columns</h3>
            <ul className="grid gap-x-6 gap-y-1 text-[13px] sm:grid-cols-2">
              {columns.map((c) => (
                <li key={c.header} className="flex gap-1.5">
                  <span className={c.required ? "font-medium text-fg" : "text-fg-muted"}>{c.header}</span>
                  {c.required && <span className="text-danger">*</span>}
                  {c.note && <span className="text-fg-subtle">— {c.note}</span>}
                </li>
              ))}
            </ul>
            {notes && notes.length > 0 && (
              <ul className="mt-3 list-disc space-y-1 pl-5 text-[12px] text-fg-muted">
                {notes.map((n) => (
                  <li key={n}>{n}</li>
                ))}
              </ul>
            )}
          </div>
        )}
      </div>
    </Dialog>
  );
}
