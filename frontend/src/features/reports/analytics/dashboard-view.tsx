"use client";

/* The reports dashboard and the list of reports of one group. */

import { Banknote, BarChart3, Hash, Percent, type LucideIcon } from "lucide-react";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { usePathSegments } from "@/lib/use-path";
import { ColumnChart, Donut, Legend, Meter } from "@/components/charts/charts";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { KpiCard } from "@/components/erp/report-kit";
import { PageHeader } from "@/components/ui/page";
import { QueryGate } from "@/components/ui/query-gate";
import { EmptyState, Notice } from "@/components/ui/states";
import { api, data } from "@/lib/api/client";
import { useQuery } from "@/lib/api/query";
import { amount, monthLabel, num } from "@/lib/format";
import { FilterBar, type Values } from "./filter-bar";
import { GROUPS, formatValue, reportHref, useCatalogue, useFilterOptions, type ReportCardDef, type ReportCatalogue } from "./shared";

interface Chart {
  key: string;
  title: string;
  type: "column" | "bar" | "donut";
  report: string | null;
  labels: string[];
  series: { name: string; data: string[] }[];
}

interface Dashboard {
  period: { from: string; to: string } | null;
  cards: ReportCardDef[];
  charts: Chart[];
}

const KPI_ICON: Partial<Record<ReportCardDef["type"], LucideIcon>> = { money: Banknote, int: Hash, qty: Hash, percent: Percent };
const KPI_TONES = ["accent", "info", "warning", "success", "danger"] as const;
const COLORS = ["var(--chart-1)", "var(--chart-2)", "var(--chart-3)", "var(--chart-4)", "var(--chart-5)"];

/** "2026-12" -> "Dec 26", "2026-12-05" -> "05/12". Anything else is left as it is. */
function shortLabel(value: string): string {
  const month = /^(\d{4})-(\d{2})$/.exec(value);
  if (month) return monthLabel(Number(month[1]), Number(month[2]) - 1);
  const day = /^\d{4}-(\d{2})-(\d{2})$/.exec(value);
  return day ? `${day[2]}/${day[1]}` : value;
}

export function ReportsDashboardView() {
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const applied: Values = Object.fromEntries(params);
  const query = params.toString();

  const catalogue = useCatalogue();
  const options = useFilterOptions();
  const dashboard = useQuery<Dashboard>(`reports:dashboard:${query}`, () => data(api.get<{ data: Dashboard }>("reports/dashboard", applied)));

  const go = (values: Values) => {
    const next = new URLSearchParams(Object.entries(values).filter(([, v]) => v !== "")).toString();
    router.push(next ? `${pathname}?${next}` : pathname, { scroll: false });
  };
  const href = (key: string) => {
    const report = catalogue.data?.reports.find((r) => r.key === key);
    return report ? `${reportHref(report)}${query ? `?${query}` : ""}` : null;
  };
  const view = dashboard.data;

  return (
    <>
      <PageHeader
        crumbs={[{ label: "Reports & Analytics" }]}
        title="Reports Dashboard"
        description="Every figure comes from the report it links to. Amounts in LKR; outstanding and ageing are as at today. Refreshed at most once a minute."
      />
      <Card className="mb-4 overflow-hidden">
        <FilterBar
          key={query}
          definition={{ filters: ["period", "branch_id", "sales_representative_id"], groupings: {}, searchable: false }}
          options={options.data}
          applied={applied}
          onApply={go}
          onReset={() => go({})}
        />
      </Card>

      <QueryGate query={dashboard}>
        {view && view.cards.length === 0 && view.charts.length === 0 && (
          <Card>
            <EmptyState title="Nothing to show" description="Your role has no sales, collection or receivable reports. The reports you may open are listed below." />
          </Card>
        )}
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          {view?.cards.map((c, i) => {
            const card = <KpiCard label={c.label} value={formatValue(c.type, c.value)} note={c.note} icon={KPI_ICON[c.type] ?? BarChart3} tone={KPI_TONES[i % KPI_TONES.length]} />;
            const to = c.report ? href(c.report) : null;
            return to ? (
              <Link key={c.label} href={to} className="block rounded-xl focus-visible:outline-2 focus-visible:outline-accent">
                {card}
              </Link>
            ) : (
              <div key={c.label}>{card}</div>
            );
          })}
        </div>
        <div className="mt-3 grid grid-cols-1 gap-3 xl:grid-cols-2">
          {view?.charts.map((chart) => (
            <ChartCard key={chart.key} chart={chart} href={chart.report ? href(chart.report) : null} />
          ))}
        </div>
      </QueryGate>

      <div className="mt-5">
        <QueryGate query={catalogue}>{catalogue.data && <ReportIndex catalogue={catalogue.data} />}</QueryGate>
      </div>
    </>
  );
}

function ChartCard({ chart, href }: { chart: Chart; href: string | null }) {
  const series = chart.series.map((s, i) => ({ name: s.name, color: COLORS[i % COLORS.length], data: s.data.map((v) => num(v)) }));
  const values = series[0]?.data ?? [];
  const max = Math.max(0, ...values);

  return (
    <Card>
      <CardHeader
        title={chart.title}
        actions={
          href ? (
            <Link href={href} className="text-[13px] text-accent hover:underline">
              View report
            </Link>
          ) : undefined
        }
      />
      <CardBody>
        {chart.labels.length === 0 ? (
          <p className="py-6 text-center text-[13px] text-fg-muted">Nothing recorded for this period.</p>
        ) : chart.type === "column" ? (
          <>
            <ColumnChart labels={chart.labels.map(shortLabel)} series={series} ariaLabel={chart.title} />
            {series.length > 1 && <Legend items={series.map((s) => ({ label: s.name, color: s.color }))} />}
          </>
        ) : chart.type === "donut" ? (
          <Donut data={chart.labels.map((label, i) => ({ label, value: values[i], color: COLORS[i % COLORS.length] }))} />
        ) : (
          <ul className="space-y-2.5">
            {chart.labels.map((label, i) => (
              <li key={`${label}-${i}`}>
                <div className="mb-1 flex justify-between gap-3 text-[13px]">
                  <span className="truncate text-fg">{label}</span>
                  <span className="tnum text-fg-muted">{amount(values[i])}</span>
                </div>
                <Meter value={Math.max(0, values[i])} max={max} label={label} />
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  );
}

/** Links to the reports the user may open, and what is missing for the ones that do not exist. */
function ReportIndex({ catalogue, group }: { catalogue: ReportCatalogue; group?: string }) {
  const groups = group ? [group] : Object.keys(GROUPS);

  return (
    <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
      {groups.map((g) => {
        const reports = catalogue.reports.filter((r) => r.group === g);
        const missing = catalogue.unavailable.filter((u) => u.group === g);
        if (reports.length === 0) return null;
        return (
          <Card key={g} className={group ? "lg:col-span-2" : undefined}>
            <CardHeader title={GROUPS[g]} />
            <ul className="divide-y divide-border">
              {reports.map((r) => (
                <li key={r.key}>
                  <Link href={reportHref(r)} className="block px-4 py-2.5 hover:bg-surface-2">
                    <span className="block text-[13px] font-medium text-fg">{r.title}</span>
                    <span className="block text-[12px] text-fg-muted">{r.description}</span>
                  </Link>
                </li>
              ))}
              {missing.map((u) => (
                <li key={u.title} className="px-4 py-2.5">
                  <span className="block text-[13px] font-medium text-fg-muted">{u.title} (not available)</span>
                  <span className="block text-[12px] text-fg-subtle">{u.dependency}</span>
                </li>
              ))}
            </ul>
          </Card>
        );
      })}
    </div>
  );
}

/** The group named in the address. The static export pre-renders one placeholder page, so it is read in the browser. */
export function ReportGroupRoute() {
  const [, group = ""] = usePathSegments();
  return <ReportGroupView group={group} />;
}

export function ReportGroupView({ group }: { group: string }) {
  const catalogue = useCatalogue();
  const title = GROUPS[group];

  return (
    <>
      <PageHeader crumbs={[{ label: "Reports & Analytics", href: "/reports" }, { label: title ?? "Reports" }]} title={title ? `${title} reports` : "Reports"} />
      <QueryGate query={catalogue}>
        {catalogue.data && catalogue.data.reports.some((r) => r.group === group) ? (
          <ReportIndex catalogue={catalogue.data} group={group} />
        ) : (
          <Notice tone="warning" title="No reports here">
            There are no reports of this kind that your role allows.
          </Notice>
        )}
      </QueryGate>
    </>
  );
}
