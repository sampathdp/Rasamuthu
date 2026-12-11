"use client";

import { PanelLeftClose, PanelLeftOpen, X } from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { cn } from "@/lib/cn";
import { useSession } from "@/lib/session";
import { NAV, isActive } from "./nav";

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
  const sections = NAV.map((section) => ({ ...section, items: section.items.filter((item) => !item.permission || can(item.permission)) })).filter(
    (section) => section.items.length > 0,
  );

  return (
    <>
      {mobileOpen && <div className="no-print fixed inset-0 z-40 bg-black/50 lg:hidden" onClick={onCloseMobile} aria-hidden />}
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
        <div className={cn("flex h-14 shrink-0 items-center gap-3 border-b border-sidebar-border px-4", collapsed && "lg:justify-center lg:px-0")}>
          <div className="grid size-8 shrink-0 place-items-center rounded-lg bg-sidebar-active font-display text-[15px] font-bold text-white">W</div>
          <div className={cn("min-w-0 leading-tight", collapsed && "lg:hidden")}>
            <div className="truncate font-display text-[14px] font-semibold">Wellawaya ERP</div>
            <div className="truncate text-[11px] text-sidebar-muted">{user ? "Integrated Trading" : "Signing in…"}</div>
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
        <nav aria-label="Main navigation" className="sidebar-scroll flex-1 overflow-y-auto px-2.5 py-3">
          {sections.map((section) => (
            <div key={section.title} className="mb-3">
              <div
                className={cn(
                  "px-2.5 pb-1 pt-1 text-[10.5px] font-semibold uppercase tracking-[0.09em] text-sidebar-muted/80",
                  collapsed && "lg:sr-only",
                )}
              >
                {section.title}
              </div>
              <ul className="space-y-0.5">
                {section.items.map((item) => {
                  const active = isActive(pathname, item.href);
                  const Icon = item.icon;
                  return (
                    <li key={item.href}>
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
                        )}
                      >
                        {active && <span className="absolute inset-y-1.5 left-0 w-[3px] rounded-r bg-sidebar-active" aria-hidden />}
                        <Icon className={cn("size-[18px] shrink-0", active ? "text-sidebar-active" : "text-sidebar-muted group-hover:text-sidebar-fg")} aria-hidden />
                        <span className={cn("truncate", collapsed && "lg:sr-only")}>{item.label}</span>
                      </Link>
                    </li>
                  );
                })}
              </ul>
            </div>
          ))}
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
            {collapsed ? <PanelLeftOpen className="size-[18px]" /> : <PanelLeftClose className="size-[18px]" />}
            <span className={cn(collapsed && "sr-only")}>Collapse</span>
          </button>
        </div>
      </aside>
    </>
  );
}
