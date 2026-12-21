"use client";

import { ChevronDown, PanelLeftClose, PanelLeftOpen, X } from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { useState, useSyncExternalStore } from "react";
import { cn } from "@/lib/cn";
import { useSession } from "@/lib/session";
import { reportHref, useCatalogue } from "@/features/reports/analytics/shared";
import { NAV, isActive } from "./nav";

const DESKTOP_QUERY = "(min-width: 64rem)"; // Tailwind `lg`
function subscribeDesktop(onChange: () => void) {
  const query = window.matchMedia(DESKTOP_QUERY);
  query.addEventListener("change", onChange);
  return () => query.removeEventListener("change", onChange);
}
function getIsDesktop() {
  return window.matchMedia(DESKTOP_QUERY).matches;
}

/** The reports of one group, listed under its sidebar entry. Shares the catalogue the report pages load. */
function ReportSubItems({ group, pathname, onNavigate }: { group: string; pathname: string; onNavigate: () => void }) {
  const catalogue = useCatalogue();
  const reports = catalogue.data?.reports.filter((r) => r.group === group) ?? [];
  if (reports.length === 0) return null;

  return (
    <ul className="ml-[21px] mt-0.5 space-y-0.5 border-l border-sidebar-border pl-2.5">
      {reports.map((report) => {
        const href = reportHref(report);
        const active = pathname === href;
        return (
          <li key={report.key}>
            <Link
              href={href}
              onClick={onNavigate}
              aria-current={active ? "page" : undefined}
              title={report.title}
              className={cn(
                "flex h-8 items-center rounded-md px-2.5 text-[12.5px] transition-colors focus-visible:outline-2 focus-visible:outline-sidebar-active",
                active
                  ? "bg-sidebar-2 font-medium text-white"
                  : "text-sidebar-muted hover:bg-sidebar-2/70 hover:text-sidebar-fg",
              )}
            >
              <span className="truncate">{report.title}</span>
            </Link>
          </li>
        );
      })}
    </ul>
  );
}

export function Sidebar({
  collapsed,
  onToggleCollapsed,
  mobileOpen,
  onCloseMobile,
}: {
  collapsed: boolean;
  onToggleCollapsed: () => void;
  mobileOpen: boolean;
  onCloseMobile: () => void;
}) {
  const pathname = usePathname();
  const { can, user } = useSession();
  const sections = NAV.map((section) => ({
    ...section,
    items: section.items.filter(
      (item) => (!item.permission || can(item.permission)) && (!item.anyOf || item.anyOf.some(can)),
    ),
  })).filter((section) => section.items.length > 0);
  const activeTitle =
    sections.find((section) =>
      section.items.some((item) => isActive(pathname, item.href, item.exact)),
    )?.title ?? null;

  // Accordion: one section open at a time, defaulting to the one holding the current page.
  // Re-sync when the route changes (state adjusted during render, not in an effect).
  const [openTitle, setOpenTitle] = useState<string | null>(activeTitle);
  const [syncedPath, setSyncedPath] = useState(pathname);
  if (syncedPath !== pathname) {
    setSyncedPath(pathname);
    setOpenTitle(activeTitle);
  }

  // Icon-only rail applies on desktop only; mobile drawer always shows the full accordion.
  const isDesktop = useSyncExternalStore(
    subscribeDesktop,
    getIsDesktop,
    () => false,
  );
  const collapsedDesktop = collapsed && isDesktop;

  // Report groups open by themselves while one of their pages is shown; the chevron overrides that.
  const [toggledGroups, setToggledGroups] = useState<Record<string, boolean>>({});

  return (
    <>
      {mobileOpen && (
        <div
          className="no-print fixed inset-0 z-40 bg-black/50 lg:hidden"
          onClick={onCloseMobile}
          aria-hidden
        />
      )}
      <aside
        id="app-sidebar"
        className={cn(
          "no-print fixed inset-y-0 left-0 z-40 flex flex-col bg-sidebar text-sidebar-fg transition-[transform,width,visibility] duration-200 ease-out",
          "w-[264px] lg:sticky lg:top-0 lg:h-screen lg:translate-x-0",
          collapsed ? "lg:w-[68px]" : "lg:w-[248px]",
          mobileOpen ? "translate-x-0" : "-translate-x-full max-lg:invisible",
        )}
      >
        {/* Brand */}
        <div
          className={cn(
            "flex h-14 shrink-0 items-center gap-3 border-b border-sidebar-border px-4",
            collapsed && "lg:justify-center lg:px-0",
          )}
        >
          <div className="grid size-8 shrink-0 place-items-center rounded-lg bg-sidebar-active font-display text-[15px] font-bold text-white">
            R
          </div>
          <div
            className={cn("min-w-0 leading-tight", collapsed && "lg:hidden")}
          >
            <div className="truncate font-display text-[14px] font-semibold">
              Rasamuthu Food
            </div>
            <div className="truncate text-[11px] text-sidebar-muted">
              {user ? "ERP" : "Signing in…"}
            </div>
          </div>
          <button
            type="button"
            onClick={onCloseMobile}
            className="ml-auto grid size-8 place-items-center rounded-md text-sidebar-muted hover:bg-sidebar-2 hover:text-sidebar-fg lg:hidden"
            aria-label="Close navigation"
          >
            <X className="size-4" />
          </button>
        </div>

        {/* Navigation */}
        <nav
          aria-label="Main navigation"
          className="sidebar-scroll flex-1 overflow-y-auto px-2.5 py-3"
        >
          {sections.map((section) => {
            const sectionId = `nav-section-${section.title.toLowerCase().replace(/[^a-z0-9]+/g, "-")}`;
            const hasActive = section.title === activeTitle;
            // In icon-only mode every item stays visible; otherwise only the open section shows its items.
            const open = collapsedDesktop || openTitle === section.title;
            return (
              <div key={section.title} className="mb-1">
                <button
                  type="button"
                  onClick={() =>
                    setOpenTitle((current) =>
                      current === section.title ? null : section.title,
                    )
                  }
                  aria-expanded={open}
                  aria-controls={sectionId}
                  className={cn(
                    "flex h-8 w-full items-center gap-2 rounded-md px-2.5 text-[10.5px] font-semibold uppercase tracking-[0.09em] transition-colors",
                    "hover:bg-sidebar-2/60 focus-visible:outline-2 focus-visible:outline-sidebar-active",
                    hasActive
                      ? "text-sidebar-fg"
                      : "text-sidebar-muted/80 hover:text-sidebar-fg",
                    collapsed && "lg:hidden",
                  )}
                >
                  <span className="truncate">{section.title}</span>
                  {hasActive && !open && (
                    <span
                      className="size-1.5 shrink-0 rounded-full bg-sidebar-active"
                      aria-hidden
                    />
                  )}
                  <ChevronDown
                    className={cn(
                      "ml-auto size-3.5 shrink-0 transition-transform duration-200",
                      open ? "rotate-0" : "-rotate-90",
                    )}
                    aria-hidden
                  />
                </button>
                <div
                  id={sectionId}
                  inert={!open}
                  className={cn(
                    "grid transition-[grid-template-rows,opacity] duration-200 ease-out",
                    open
                      ? "grid-rows-[1fr] opacity-100"
                      : "grid-rows-[0fr] opacity-0",
                  )}
                >
                  <ul className="space-y-0.5 overflow-hidden pb-1">
                    {section.items.map((item) => {
                      const active = isActive(pathname, item.href, item.exact);
                      const Icon = item.icon;
                      const group = item.reportGroup;
                      const groupOpen = !!group && !collapsedDesktop && (toggledGroups[item.href] ?? active);
                      return (
                        <li key={item.href} className="relative">
                          <Link
                            href={item.href}
                            onClick={onCloseMobile}
                            title={collapsed ? item.label : undefined}
                            aria-current={active ? "page" : undefined}
                            className={cn(
                              "group relative flex h-9 items-center gap-3 rounded-lg px-2.5 text-[13.5px] transition-colors",
                              "focus-visible:outline-2 focus-visible:outline-sidebar-active",
                              active
                                ? "bg-sidebar-2 font-medium text-white"
                                : "text-sidebar-muted hover:bg-sidebar-2/70 hover:text-sidebar-fg",
                              collapsed && "lg:justify-center lg:px-0",
                              group && !collapsedDesktop && "pr-9",
                            )}
                          >
                            {active && (
                              <span
                                className="absolute inset-y-1.5 left-0 w-[3px] rounded-r bg-sidebar-active"
                                aria-hidden
                              />
                            )}
                            <Icon
                              className={cn(
                                "size-[18px] shrink-0",
                                active
                                  ? "text-sidebar-active"
                                  : "text-sidebar-muted group-hover:text-sidebar-fg",
                              )}
                              aria-hidden
                            />
                            <span
                              className={cn(
                                "truncate",
                                collapsed && "lg:sr-only",
                              )}
                            >
                              {item.label}
                            </span>
                          </Link>
                          {group && !collapsedDesktop && (
                            <>
                              <button
                                type="button"
                                onClick={() => setToggledGroups((current) => ({ ...current, [item.href]: !groupOpen }))}
                                aria-expanded={groupOpen}
                                aria-label={`${groupOpen ? "Hide" : "Show"} ${item.label}`}
                                className="absolute right-1.5 top-1.5 grid size-6 place-items-center rounded-md text-sidebar-muted hover:bg-sidebar-2 hover:text-sidebar-fg focus-visible:outline-2 focus-visible:outline-sidebar-active"
                              >
                                <ChevronDown
                                  className={cn("size-3.5 transition-transform duration-200", groupOpen ? "rotate-0" : "-rotate-90")}
                                  aria-hidden
                                />
                              </button>
                              {groupOpen && <ReportSubItems group={group} pathname={pathname} onNavigate={onCloseMobile} />}
                            </>
                          )}
                        </li>
                      );
                    })}
                  </ul>
                </div>
              </div>
            );
          })}
        </nav>

        {/* Collapse control (desktop) */}
        <div className="hidden shrink-0 border-t border-sidebar-border p-2.5 lg:block">
          <button
            type="button"
            onClick={onToggleCollapsed}
            aria-label={collapsed ? "Expand sidebar" : "Collapse sidebar"}
            aria-expanded={!collapsed}
            aria-controls="app-sidebar"
            className={cn(
              "flex h-9 w-full items-center gap-3 rounded-lg px-2.5 text-[13px] text-sidebar-muted hover:bg-sidebar-2 hover:text-sidebar-fg",
              collapsed && "justify-center px-0",
            )}
          >
            {collapsed ? (
              <PanelLeftOpen className="size-[18px]" />
            ) : (
              <PanelLeftClose className="size-[18px]" />
            )}
            <span className={cn(collapsed && "sr-only")}>Collapse</span>
          </button>
        </div>
      </aside>
    </>
  );
}
