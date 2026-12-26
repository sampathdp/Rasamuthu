/*
 * Reads and writes simple spreadsheets in the browser, with no library: Excel .xlsx (first
 * worksheet) and .csv. Only cell values are handled: no formulas, styles or dates. An .xlsx
 * file is a ZIP of XML parts; entries are inflated with the browser's DecompressionStream.
 */

export interface SheetRow {
  /** Row number in the sheet (1 = header row). */
  rowNumber: number;
  /** Cell text keyed by the header of its column. */
  values: Record<string, string>;
}

export interface Sheet {
  headers: string[];
  rows: SheetRow[];
}

export async function readSpreadsheet(file: File): Promise<Sheet> {
  const name = file.name.toLowerCase();
  if (name.endsWith(".csv") || name.endsWith(".txt")) return toSheet(parseCsv(await file.text()));
  if (name.endsWith(".xlsx") || name.endsWith(".xlsm")) return toSheet(await parseXlsx(await file.arrayBuffer()));
  if (name.endsWith(".xls")) throw new Error("Old .xls files are not supported. In Excel use File › Save As › Excel Workbook (.xlsx).");
  throw new Error("Choose an Excel (.xlsx) or CSV file.");
}

/** Grid of cells → header row + data rows; empty rows are skipped. */
function toSheet(grid: string[][]): Sheet {
  const headerIndex = grid.findIndex((r) => r.some((c) => c.trim() !== ""));
  if (headerIndex < 0) return { headers: [], rows: [] };
  const headers = grid[headerIndex].map((h) => h.trim());
  const rows: SheetRow[] = [];
  for (let i = headerIndex + 1; i < grid.length; i++) {
    const cells = grid[i];
    if (!cells.some((c) => c.trim() !== "")) continue;
    const values: Record<string, string> = {};
    headers.forEach((h, col) => {
      if (h) values[h] = (cells[col] ?? "").trim();
    });
    rows.push({ rowNumber: i + 1, values });
  }
  return { headers: headers.filter(Boolean), rows };
}

/* ---------------------------------------------------------------- CSV */

export function parseCsv(text: string): string[][] {
  text = text.replace(/^﻿/, "");
  const delimiter = detectDelimiter(text);
  const rows: string[][] = [];
  let row: string[] = [];
  let cell = "";
  let quoted = false;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (quoted) {
      if (ch === '"' && text[i + 1] === '"') {
        cell += '"';
        i++;
      } else if (ch === '"') quoted = false;
      else cell += ch;
    } else if (ch === '"') quoted = true;
    else if (ch === delimiter) {
      row.push(cell);
      cell = "";
    } else if (ch === "\n" || ch === "\r") {
      if (ch === "\r" && text[i + 1] === "\n") i++;
      row.push(cell);
      rows.push(row);
      row = [];
      cell = "";
    } else cell += ch;
  }
  if (cell !== "" || row.length) {
    row.push(cell);
    rows.push(row);
  }
  return rows;
}

/** Excel saves CSV with ";" in locales that use a decimal comma. */
function detectDelimiter(text: string): string {
  const end = text.search(/\r|\n/);
  const firstLine = end < 0 ? text : text.slice(0, end);
  return (firstLine.match(/;/g)?.length ?? 0) > (firstLine.match(/,/g)?.length ?? 0) ? ";" : ",";
}

/* ---------------------------------------------------------------- ZIP */

interface ZipEntry {
  name: string;
  method: number;
  offset: number;
  compressedSize: number;
}

function zipEntries(buf: ArrayBuffer): Map<string, ZipEntry> {
  const view = new DataView(buf);
  let eocd = -1;
  for (let i = buf.byteLength - 22; i >= Math.max(0, buf.byteLength - 65557); i--) {
    if (view.getUint32(i, true) === 0x06054b50) {
      eocd = i;
      break;
    }
  }
  if (eocd < 0) throw new Error("This file is not a valid Excel workbook.");
  const count = view.getUint16(eocd + 10, true);
  let p = view.getUint32(eocd + 16, true);
  const decoder = new TextDecoder();
  const entries = new Map<string, ZipEntry>();
  for (let n = 0; n < count; n++) {
    if (view.getUint32(p, true) !== 0x02014b50) break;
    const method = view.getUint16(p + 10, true);
    const compressedSize = view.getUint32(p + 20, true);
    const nameLength = view.getUint16(p + 28, true);
    const extraLength = view.getUint16(p + 30, true);
    const commentLength = view.getUint16(p + 32, true);
    const offset = view.getUint32(p + 42, true);
    const name = decoder.decode(new Uint8Array(buf, p + 46, nameLength));
    entries.set(name, { name, method, offset, compressedSize });
    p += 46 + nameLength + extraLength + commentLength;
  }
  return entries;
}

async function readEntry(buf: ArrayBuffer, entry: ZipEntry): Promise<string> {
  const view = new DataView(buf);
  const start = entry.offset + 30 + view.getUint16(entry.offset + 26, true) + view.getUint16(entry.offset + 28, true);
  const data = new Uint8Array(buf, start, entry.compressedSize);
  if (entry.method === 0) return new TextDecoder().decode(data);
  if (entry.method !== 8) throw new Error("This workbook uses an unsupported compression method.");
  const stream = new Blob([data]).stream().pipeThrough(new DecompressionStream("deflate-raw"));
  return new Response(stream).text();
}

/* ---------------------------------------------------------------- XLSX read */

function xml(text: string): Document {
  return new DOMParser().parseFromString(text, "application/xml");
}

/** Elements by local name, ignoring XML namespaces. */
function els(parent: Document | Element, name: string): Element[] {
  return [...parent.getElementsByTagNameNS("*", name)];
}

function columnIndex(ref: string): number {
  let n = 0;
  for (const ch of ref.replace(/\d+$/, "").toUpperCase()) n = n * 26 + (ch.charCodeAt(0) - 64);
  return n - 1;
}

async function parseXlsx(buf: ArrayBuffer): Promise<string[][]> {
  const entries = zipEntries(buf);
  const part = async (path: string) => {
    const entry = entries.get(path);
    return entry ? readEntry(buf, entry) : null;
  };

  const workbook = await part("xl/workbook.xml");
  if (!workbook) throw new Error("This file is not a valid Excel workbook.");
  const firstSheet = els(xml(workbook), "sheet")[0];
  const relId = firstSheet?.getAttribute("r:id") ?? firstSheet?.getAttributeNS("http://schemas.openxmlformats.org/officeDocument/2006/relationships", "id");
  let sheetPath = "xl/worksheets/sheet1.xml";
  const rels = await part("xl/_rels/workbook.xml.rels");
  if (rels && relId) {
    const target = els(xml(rels), "Relationship").find((r) => r.getAttribute("Id") === relId)?.getAttribute("Target");
    if (target) sheetPath = target.startsWith("/") ? target.slice(1) : `xl/${target.replace(/^\.\//, "")}`;
  }

  const shared: string[] = [];
  const sst = await part("xl/sharedStrings.xml");
  if (sst) for (const si of els(xml(sst), "si")) shared.push(els(si, "t").map((t) => t.textContent ?? "").join(""));

  const sheet = await part(sheetPath);
  if (!sheet) throw new Error("The workbook has no worksheet.");
  const grid: string[][] = [];
  for (const row of els(xml(sheet), "row")) {
    const r = Number(row.getAttribute("r")) - 1;
    const cells: string[] = [];
    els(row, "c").forEach((c, i) => {
      const ref = c.getAttribute("r");
      const col = ref ? columnIndex(ref) : i;
      const type = c.getAttribute("t");
      const raw = els(c, "v")[0]?.textContent ?? "";
      let value: string;
      if (type === "s") value = shared[Number(raw)] ?? "";
      else if (type === "inlineStr") value = els(c, "t").map((t) => t.textContent ?? "").join("");
      else if (type === "b") value = raw === "1" ? "TRUE" : "FALSE";
      else value = type === "n" || !type ? cleanNumber(raw) : raw;
      cells[col] = value;
    });
    grid[r >= 0 ? r : grid.length] = Array.from(cells, (v) => v ?? "");
  }
  return Array.from(grid, (r) => r ?? []);
}

/** Excel stores 85.5 as 85.499999999999986 at times; round binary noise away. */
function cleanNumber(raw: string): string {
  if (!/^-?\d+\.\d{10,}$/.test(raw)) return raw;
  return String(Number(Number(raw).toPrecision(12)));
}

/* ---------------------------------------------------------------- XLSX write */

export type XlsxValue = string | number | { money: number };

const CRC_TABLE = (() => {
  const t = new Uint32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    t[n] = c >>> 0;
  }
  return t;
})();

function crc32(data: Uint8Array): number {
  let c = 0xffffffff;
  for (const b of data) c = CRC_TABLE[(c ^ b) & 0xff] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
}

/** Uncompressed ("stored") ZIP archive. */
function zip(files: { name: string; content: string }[]): Blob {
  const enc = new TextEncoder();
  const parts: Uint8Array[] = [];
  const central: Uint8Array[] = [];
  let offset = 0;
  for (const file of files) {
    const name = enc.encode(file.name);
    const data = enc.encode(file.content);
    const crc = crc32(data);
    const local = new DataView(new ArrayBuffer(30));
    local.setUint32(0, 0x04034b50, true);
    local.setUint16(4, 20, true);
    local.setUint32(14, crc, true);
    local.setUint32(18, data.length, true);
    local.setUint32(22, data.length, true);
    local.setUint16(26, name.length, true);
    parts.push(new Uint8Array(local.buffer), name, data);

    const dir = new DataView(new ArrayBuffer(46));
    dir.setUint32(0, 0x02014b50, true);
    dir.setUint16(4, 20, true);
    dir.setUint16(6, 20, true);
    dir.setUint32(16, crc, true);
    dir.setUint32(20, data.length, true);
    dir.setUint32(24, data.length, true);
    dir.setUint16(28, name.length, true);
    dir.setUint32(42, offset, true);
    central.push(new Uint8Array(dir.buffer), name);
    offset += 30 + name.length + data.length;
  }
  const centralSize = central.reduce((a, b) => a + b.length, 0);
  const end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true);
  end.setUint16(8, files.length, true);
  end.setUint16(10, files.length, true);
  end.setUint32(12, centralSize, true);
  end.setUint32(16, offset, true);
  return new Blob([...parts, ...central, new Uint8Array(end.buffer)] as BlobPart[], {
    type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  });
}

function escapeXml(s: string): string {
  return s.replace(/[<>&"]/g, (c) => ({ "<": "&lt;", ">": "&gt;", "&": "&amp;", '"': "&quot;" })[c]!);
}

function columnName(index: number): string {
  let s = "";
  for (let n = index + 1; n > 0; n = Math.floor((n - 1) / 26)) s = String.fromCharCode(65 + ((n - 1) % 26)) + s;
  return s;
}

/**
 * Downloads a one-sheet .xlsx. A string is written as text, so codes and phone numbers keep
 * their leading zeros (empty cells of each column are text too). A number is written as a
 * number, and `{ money }` as a number with two decimals. The header row is bold.
 */
export function downloadXlsx(filename: string, sheetName: string, header: string[], rows: XlsxValue[][]) {
  downloadWorkbook(filename, [{ name: sheetName, header, rows }]);
}

export interface XlsxSheet {
  /** At most 31 characters, unique in the workbook, without \ / ? * [ ] or a colon. */
  name: string;
  header: string[];
  rows: XlsxValue[][];
}

/** Downloads an .xlsx with one or more sheets, each written as described at downloadXlsx. */
export function downloadWorkbook(filename: string, sheets: XlsxSheet[]) {
  const cell = (v: XlsxValue, r: number, c: number, style = 0) => {
    const ref = `${columnName(c)}${r}`;
    if (typeof v === "number") return `<c r="${ref}"><v>${v}</v></c>`;
    if (typeof v === "object") return `<c r="${ref}" s="3"><v>${v.money}</v></c>`;
    return `<c r="${ref}" t="inlineStr"${style ? ` s="${style}"` : ""}><is><t xml:space="preserve">${escapeXml(v)}</t></is></c>`;
  };
  const ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
  const worksheet = ({ header, rows }: XlsxSheet) => {
    const sheetRows = [header, ...rows]
      .map((row, r) => `<row r="${r + 1}">${row.map((v, c) => cell(v ?? "", r + 1, c, r === 0 ? 1 : 2)).join("")}</row>`)
      .join("");
    const cols = header.map((h, i) => `<col min="${i + 1}" max="${i + 1}" width="${Math.max(14, h.length + 4)}" style="2" customWidth="1"/>`).join("");
    return `<?xml version="1.0" encoding="UTF-8"?><worksheet ${ns}><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>${cols}</cols><sheetData>${sheetRows}</sheetData></worksheet>`;
  };
  const rel = "http://schemas.openxmlformats.org/officeDocument/2006/relationships";
  const blob = zip([
    {
      name: "[Content_Types].xml",
      content:
        '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' +
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
        sheets.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join("") +
        '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
    },
    {
      name: "_rels/.rels",
      content: `<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="${rel}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
    },
    {
      name: "xl/workbook.xml",
      content: `<?xml version="1.0" encoding="UTF-8"?><workbook ${ns} xmlns:r="${rel}"><sheets>${sheets.map((sheet, i) => `<sheet name="${escapeXml(sheet.name.slice(0, 31))}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join("")}</sheets></workbook>`,
    },
    {
      name: "xl/_rels/workbook.xml.rels",
      content: `<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${sheets.map((_, i) => `<Relationship Id="rId${i + 1}" Type="${rel}/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join("")}<Relationship Id="rId${sheets.length + 1}" Type="${rel}/styles" Target="styles.xml"/></Relationships>`,
    },
    {
      name: "xl/styles.xml",
      content:
        `<?xml version="1.0" encoding="UTF-8"?><styleSheet ${ns}><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>` +
        '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders>' +
        '<cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="4"><xf/><xf fontId="1" applyFont="1"/><xf numFmtId="49" applyNumberFormat="1"/><xf numFmtId="4" applyNumberFormat="1"/></cellXfs></styleSheet>',
    },
    ...sheets.map((sheet, i) => ({ name: `xl/worksheets/sheet${i + 1}.xml`, content: worksheet(sheet) })),
  ]);
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}
