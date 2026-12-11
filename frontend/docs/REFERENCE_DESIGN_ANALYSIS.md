# Reference Design Analysis — ABSL-Financial

**Purpose:** Record what the ABSL-Financial project looks like, what is worth keeping, and how the Wellawaya ERP prototype improves on it.
**Method:** Read-only inspection. No file in `G:\React\ABSL-Financial` was edited, created, moved, installed into or formatted. No code was copied; the new prototype re-implements the visual language from scratch.

---

## 1. What the reference project is

| Item | Finding |
|---|---|
| Location | `G:\React\ABSL-Financial` |
| Frontend | `frontend/` — React 18.3 + TypeScript 5.6, built with Vite 5, routed with React Router 7 |
| Backend | `backend/` — PHP (Laravel-style), served on `127.0.0.1:8000` behind a Vite `/api` proxy |
| Styling | One hand-written stylesheet (`src/theme.css`, ~360 lines) plus **inline `style={{…}}` objects** in every component. No Tailwind, no component library, no CSS modules. |
| Icons | Custom inline-SVG stroke icon set (`src/components/Icon.tsx`), 24×24 grid, 1.75 stroke, round caps — Lucide-like. |
| Charts | Hand-written SVG charts (`src/components/charts.tsx`, `screens/Dashboard.tsx`) with ResizeObserver sizing and hover tooltips. |
| Domain | Investment & credit management (loans, speed drafts, pawning, fixed deposits, accounting). Brand: "Tazz Investment & Credit". |
| Images | `WhatsApp Image *.jpeg` in the root are photographs of a **legacy Windows desktop system** (grey forms, dense label/input grids). They document old business screens, not the web design, and were treated as background only. |

### Reference files inspected

- `frontend/package.json`, `frontend/index.html`, `frontend/vite.config.ts`
- `frontend/src/main.tsx` (theme bootstrapping)
- `frontend/src/theme.css` (design tokens, utilities, responsive rules, print rules)
- `frontend/src/components/Shell.tsx` (sidebar, topbar, theme toggle, nav model)
- `frontend/src/components/ui.tsx` (Button, Badge, Card, PageHead, Field, Input, DateInput, Select, SearchSelect, Modal, Table, Pager, DropdownMenu, status tones, loading block)
- `frontend/src/components/charts.tsx` (AreaChart, BarChart, Donut, Spark, Gauge)
- `frontend/src/components/Icon.tsx` (icon set, header only)
- `frontend/src/components/DetailSummary.tsx` (record summary layout)
- `frontend/src/components/Notify.tsx` (toast / confirm patterns, scanned)
- `frontend/src/screens/Dashboard.tsx` (KPI tiles, panels, chart composition)
- `frontend/src/screens/Login.tsx` (two-column login card)
- `frontend/src/screens/Customers.tsx` (listing / detail patterns, scanned)
- `frontend/src/data.ts` (money / date helpers, scanned)
- One root-level legacy screenshot (`WhatsApp Image 2026-07-22 at 18.15.45.jpeg`)

---

## 2. Colour palette (exact values found in `theme.css`)

All colours are defined as CSS custom properties in **OKLCH**. The app defaults to **dark**; a light theme is applied with `[data-theme="light"]`, and accents are swapped with `[data-accent=…]`.

### Dark theme (default)

| Token | Value | Role |
|---|---|---|
| `--bg-0` | `oklch(0.165 0.012 250)` | App background |
| `--bg-1` | `oklch(0.205 0.013 250)` | Panels / cards |
| `--bg-2` | `oklch(0.245 0.014 250)` | Raised / hover |
| `--bg-3` | `oklch(0.295 0.016 252)` | Inputs / wells |
| `--line` | `oklch(0.32 0.016 252)` | Borders |
| `--tx-0` … `--tx-3` | `0.97` / `0.78` / `0.60` / `0.46` lightness, hue 250 | Primary → faint text |
| `--ac` | `oklch(0.62 0.19 256)` | Accent — "electric blue" |
| `--ac-dim` | accent at 14 % alpha | Accent tint backgrounds |
| `--ok` | `oklch(0.72 0.15 155)` | Success (green) |
| `--warn` | `oklch(0.78 0.15 70)` | Warning (amber) |
| `--bad` | `oklch(0.64 0.2 25)` | Danger (red) |
| `--info` | `oklch(0.7 0.12 220)` | Info (cyan-blue) |

### Light theme

| Token | Value |
|---|---|
| `--bg-0` | `oklch(0.985 0.002 250)` |
| `--bg-1` | `oklch(1 0 0)` (white) |
| `--line` | `oklch(0.92 0.004 250)` |
| `--tx-0` | `oklch(0.20 0.012 250)` |
| `--ac` | `oklch(0.55 0.22 256)` |
| `--ok` / `--warn` / `--bad` | `oklch(0.58 0.15 155)` / `oklch(0.62 0.14 65)` / `oklch(0.56 0.2 25)` |

### Brand variant (`data-accent="brand"`, the shipped default)
Navy `oklch(0.2 0.035 266)`, near-black `oklch(0.13 0.016 268)` and gold `oklch(0.78 0.13 84)`. In light mode the **sidebar stays dark navy** while the content area is white — the strongest, most recognisable trait of the reference.

### Other accents available
Orange (hue 45), green (158), violet (290), red (22).

---

## 3. Typography

| Use | Font | Size / weight |
|---|---|---|
| UI and headings | **Outfit** (Google Fonts) | Body 14 px / 1.45; headings 600, letter-spacing −0.02em |
| Figures, codes | **JetBrains Mono**, `tabular-nums` | 10.5–13 px |
| Display (KPIs, brand) | References **Saira** and **IBM Plex Sans** inline, but neither is loaded — the browser silently falls back | — |
| Page title | 25 px | 600 |
| Eyebrow / labels | 10–11.5 px, uppercase, letter-spacing 0.06–0.12em | 600 |
| Table header | 11 px uppercase, letter-spacing 0.06em | 600 |
| Table cell | 13 px | 400 |
| Button | 12.5 (sm) / 13.5 px | 600 |

---

## 4. Shape, depth and spacing

- **Radii:** `--r-s` 8 px (inputs, buttons, nav items), `--r-m` 12 px, `--r-l` 16 px (cards, modals), `--r-xl` 24 px (login card). Badges are full pills.
- **Shadows:** three levels (`--sh-1` hairline, `--sh-2` popover, `--sh-3` modal). Dark mode leans on borders; light mode adds a soft card shadow.
- **Spacing:** utility gaps 4/8/12/16/20/24 px; cards 16–20 px padding; page grids 16 px gaps.
- **Layout constants:** sidebar 248 px, topbar 60 px, sticky translucent topbar with `backdrop-filter: blur(10px)`.
- **Motion:** custom easing `cubic-bezier(.22,.61,.36,1)`, fade-up on page load, chart draw-on animations, button lift on hover (`translateY(-1px)` + brightness). Reduced-motion respected.

---

## 5. Layout and component patterns

| Pattern | How the reference does it |
|---|---|
| **Shell** | Fixed-height sticky sidebar (logo + company name + uppercase tagline), collapsible uppercase section headers, nested groups for reports; sticky topbar with theme toggle, notification bell, avatar, logout. |
| **Sidebar items** | 13 px label + 17 px icon; active = accent-tint fill + accent border + accent text; "SOON" chip for unbuilt items. |
| **Page header** | Optional 42 px icon tile, eyebrow breadcrumb, 25 px title, muted sub-title, actions on the right (plus window-minimise/maximise buttons). |
| **KPI card** | Label + coloured icon, large figure, note line, optional sparkline. |
| **Panels** | Card with 14 px title, 11.5 px muted subtitle, right-aligned legend/actions. |
| **Tables** | Sticky uppercase header, click-to-sort on every column (sorts by parsing rendered cell text), row hover, centred empty text, Prev/Next pager. |
| **Badges** | Pill with optional dot; tones neutral/blue/green/amber/red; a regex maps status words to tones. |
| **Forms** | Label above input, uppercase 11.5 px label; inputs with well background; custom chevron selects; dd-mm-yyyy text date input backed by a hidden native picker; type-ahead `SearchSelect`. |
| **Modal** | Blurred overlay, sticky header with title/subtitle, minimise/maximise/close buttons, sticky footer. |
| **Detail summary** | Hero figure, stat strip with dividers, progress timeline, definition-list groups. |
| **Notifications** | Toast stack top-right, confirmation dialog, notification centre. |
| **Loading / empty / error** | Spinner block "Loading…", centred faint "No records", red `ErrorBanner` (multi-line list). |
| **Login** | Two-column card: gradient brand panel with features list, form on the right; radial-glow + dotted background. |
| **Print** | `@media print` hides sidebar/topbar; `@page A4 margin 0`. |
| **Responsive** | Sidebar becomes off-canvas drawer below 900 px with scrim; KPI grids drop to 2 then 1 column; some columns hidden below 560 px. |

---

## 6. Strengths (keep)

1. **Coherent token system** in OKLCH with consistent semantic roles and theme switching — easy to re-skin.
2. **Dark navy sidebar + light content** (brand light mode) gives a strong, professional identity.
3. **Tabular, monospaced figures** — numbers line up in tables and KPIs.
4. **Dense, business-appropriate tables** with sticky headers, sortable columns, and status pills.
5. **Uppercase eyebrow labels** create a clear hierarchy without large headings.
6. **Thoughtful details:** async buttons auto-disable to stop double submits, dropdowns flip when near the viewport edge, dd-mm-yyyy dates for local users.
7. **Hand-written SVG charts** — no heavy chart dependency, themable through CSS variables.
8. **Print styles** exist for documents.

## 7. Weaknesses (fix)

1. **Inline styles everywhere** — the same button/input/table styles are restated in hundreds of places; hover and focus states need global CSS hacks (`.mms-btn:hover`), and consistency drifts (e.g. two input styles on the login page).
2. **Missing fonts** — Saira and IBM Plex Sans are referenced but never loaded, so KPI figures and the login title fall back to system fonts.
3. **Weak focus visibility** — inputs use `outline: none` with no replacement focus ring in most places; keyboard users lose their position.
4. **Contrast** — `--tx-3` faint text (`0.46` dark / `0.70` light) is below WCAG AA for small text and is used for empty states and axis labels.
5. **Monospace for all figures** makes large KPI numbers feel technical; JetBrains Mono at 24 px is wide.
6. **Sorting by rendered text** is fragile (dates, currency and badges are parsed back out of JSX).
7. **Pagination** is Prev/Next only, with no page-size choice or record range.
8. **Modals have desktop "window" controls** (minimise/maximise) — unusual for web users and they add visual noise to every page header.
9. **No form-level validation pattern** — errors arrive from the API as a banner; fields are not marked individually.
10. **Heavy decorative effects** on login and detail pages (multi-radial glows, gradient text on amounts) that conflict with the otherwise restrained ERP style.
11. **Mixed default theme** — dark by default; for long data-entry sessions and printed documents a light working surface reads better.
12. **Nav "SOON" items** shown to admins expose unfinished structure without explaining it.

---

## 8. Proposed design system for Wellawaya ERP

### Direction
"Same family, better tailored": keep the navy sidebar, blue accent, uppercase eyebrows, pill status badges and tabular figures; move to a **light working surface by default** (dark mode still available), a utility-first implementation (Tailwind CSS v4 tokens), visible focus rings and per-field validation.

### Tokens (CSS variables, mapped into Tailwind `@theme`)

| Token | Light | Dark | Notes |
|---|---|---|---|
| `--background` | `oklch(0.975 0.003 250)` | `oklch(0.165 0.012 250)` | Slightly cooler than reference light for contrast with white cards |
| `--surface` | `oklch(1 0 0)` | `oklch(0.205 0.013 250)` | Cards, tables, dialogs |
| `--surface-2` | `oklch(0.965 0.004 250)` | `oklch(0.245 0.014 250)` | Table headers, hover, wells |
| `--border` | `oklch(0.905 0.006 250)` | `oklch(0.32 0.016 252)` | |
| `--fg` | `oklch(0.22 0.015 255)` | `oklch(0.97 0.004 250)` | |
| `--fg-muted` | `oklch(0.47 0.015 255)` | `oklch(0.76 0.01 250)` | AA on white (≈ 7:1) |
| `--fg-subtle` | `oklch(0.56 0.014 255)` | `oklch(0.64 0.012 250)` | AA for 12 px+ (≈ 4.7:1); replaces reference `--tx-3` |
| `--accent` | `oklch(0.52 0.19 258)` | `oklch(0.66 0.17 256)` | Reference blue, deepened for AA button text |
| `--sidebar` | `oklch(0.21 0.035 262)` | `oklch(0.145 0.02 262)` | Reference brand navy |
| `--success` / `--warning` / `--danger` / `--info` | hues 155 / 65 / 25 / 230 | lighter equivalents | Same hues as reference |

### Typography
- **Inter** for UI and body (better legibility than Outfit at 12–14 px in dense tables), with `tabular-nums` on all figures — replaces monospaced figures.
- **Outfit** kept for brand, page titles and KPI figures — preserves the reference's character.
- **JetBrains Mono** kept only for document numbers, SKUs and codes.
- Scale: 11 px eyebrow / 12 px meta / 13 px table / 14 px body / 20 px page title / 24 px KPI. Page title reduced from 25 px to 20 px for density.

### Shape and depth
Radii 6 / 8 / 12 px (inputs and buttons 8 px, cards 12 px). Light mode: 1 px border + very soft shadow; dark mode: borders only. Motion limited to 120–200 ms colour/opacity transitions; no draw-on chart animations, no hover lift.

### Component improvements
| Area | Improvement |
|---|---|
| Buttons | Primary / secondary / ghost / danger / subtle variants with a 2 px accent focus ring; loading state with spinner |
| Inputs | Visible focus ring, error state with message under the field, required markers, inline help |
| Tables | Typed column definitions with explicit sort values, sticky header, numeric right alignment, responsive column hiding, row actions, page-size selector with "1–10 of 48" range |
| Filters | Toolbar: search + select filters + "Clear filters" + result count |
| Status | Badge tones mapped explicitly per status (no regex guessing) |
| Detail views | Right-hand drawer for master records; full document view for GRN/invoice with print layout |
| Dialogs | Standard centred dialog and confirmation dialog without window controls; Esc and overlay click to close; focus moves into dialog |
| Empty / loading | Icon + title + guidance + action empty state; skeleton rows for loading |
| Demo clarity | Persistent "Demo data" chip in topbar, notes on every synthetic tax figure, one-click reset with confirmation |
| Responsive | Off-canvas sidebar below 1024 px, collapsible (icon-only) sidebar on desktop, stacked forms on mobile, tables scroll horizontally with priority columns |

