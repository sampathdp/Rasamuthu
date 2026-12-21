"use client";

import { Building2, ChevronDown, Download, LogOut, Menu, Moon, Smartphone, Sun, UserCog } from "lucide-react";
import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { THEME_KEY } from "@/lib/config";
import { label, longDate } from "@/lib/format";
import { mobileReleaseUrl, useLatestMobileRelease } from "@/lib/mobile-release";
import { useSession } from "@/lib/session";

function initials(name: string) {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0]?.toUpperCase())
    .join("");
}

export function Topbar({ onOpenMobile }: { onOpenMobile: () => void }) {
  const { user, signOut } = useSession();
  // Shown only once the deploy workflow has published a build.
  const app = useLatestMobileRelease().data;
  const [menuOpen, setMenuOpen] = useState(false);
  const [theme, setTheme] = useState<"light" | "dark" | null>(null);
  const menuRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- read the theme applied by the pre-paint script
    setTheme(document.documentElement.dataset.theme === "dark" ? "dark" : "light");
  }, []);

  useEffect(() => {
    if (!menuOpen) return;
    const onDown = (e: MouseEvent) => {
      if (!menuRef.current?.contains(e.target as Node)) setMenuOpen(false);
    };
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setMenuOpen(false);
    document.addEventListener("mousedown", onDown);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onDown);
      document.removeEventListener("keydown", onKey);
    };
  }, [menuOpen]);

  const toggleTheme = () => {
    const next = theme === "dark" ? "light" : "dark";
    setTheme(next);
    document.documentElement.dataset.theme = next;
    try {
      localStorage.setItem(THEME_KEY, next);
    } catch {
      /* storage unavailable — theme applies for this visit only */
    }
  };

  const name = user?.name ?? "";
  const role = user?.roles?.map(label).join(", ") ?? "";

  return (
    <header className="no-print sticky top-0 z-30 flex h-16 items-center gap-3 border-b border-border bg-surface/85 px-4 backdrop-blur supports-[backdrop-filter]:bg-surface/75 sm:px-6">
      <button
        type="button"
        onClick={onOpenMobile}
        className="grid size-9 place-items-center rounded-lg text-fg-muted hover:bg-surface-2 hover:text-fg lg:hidden"
        aria-label="Open navigation"
        aria-controls="app-sidebar"
      >
        <Menu className="size-5" />
      </button>

      <div className="hidden min-w-0 text-[13px] text-fg-muted md:block">{user ? longDate(new Date()) : " "}</div>

      <div className="ml-auto flex items-center gap-1.5 sm:gap-2">
        {app && (
          <a
            href={mobileReleaseUrl(app)}
            download={app.file}
            className="inline-flex h-9 items-center gap-2 rounded-lg border border-accent-line bg-accent-soft px-2.5 text-[13px] font-medium text-accent hover:bg-accent-line/30 sm:px-3"
            title={`Download the Android app, version ${app.version}`}
            aria-label={`Download the Android app, version ${app.version}`}
          >
            <Smartphone className="size-4 shrink-0" aria-hidden />
            <span className="hidden sm:inline">Get the app</span>
            <Download className="size-4 shrink-0" aria-hidden />
          </a>
        )}

        <button
          type="button"
          onClick={toggleTheme}
          className="grid size-9 place-items-center rounded-lg border border-border bg-surface text-fg-muted shadow-xs hover:bg-surface-2 hover:text-fg"
          aria-label={theme === "dark" ? "Switch to light theme" : "Switch to dark theme"}
          title={theme === "dark" ? "Light theme" : "Dark theme"}
        >
          {theme === "dark" ? <Sun className="size-[18px]" /> : <Moon className="size-[18px]" />}
        </button>

        <div ref={menuRef} className="relative">
          <button
            type="button"
            onClick={() => setMenuOpen((o) => !o)}
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            className="flex h-9 items-center gap-2 rounded-full border border-border bg-surface pl-1 pr-2.5 shadow-xs hover:bg-surface-2"
          >
            <span className="grid size-7 place-items-center rounded-full bg-accent text-[12px] font-semibold text-on-accent">
              {name ? initials(name) : ""}
            </span>
            <span className="hidden max-w-[160px] truncate text-[13px] font-medium text-fg sm:block">{name}</span>
            <ChevronDown className="size-4 text-fg-subtle" aria-hidden />
          </button>
          {menuOpen && (
            <div role="menu" className="absolute right-0 top-11 z-40 w-60 animate-pop-in rounded-xl border border-border bg-surface p-1.5 shadow-pop">
              <div className="border-b border-border px-2.5 pb-2 pt-1">
                <div className="truncate text-[13px] font-medium text-fg">{name}</div>
                <div className="truncate text-[12px] text-fg-muted">{role || user?.username}</div>
              </div>
              <div className="py-1">
                <Link role="menuitem" href="/settings/profile" onClick={() => setMenuOpen(false)} className="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-[13px] text-fg hover:bg-surface-2">
                  <UserCog className="size-4 text-fg-subtle" /> User profile
                </Link>
                <Link role="menuitem" href="/settings/business" onClick={() => setMenuOpen(false)} className="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-[13px] text-fg hover:bg-surface-2">
                  <Building2 className="size-4 text-fg-subtle" /> Business &amp; branches
                </Link>
              </div>
              <div className="border-t border-border pt-1">
                <button
                  role="menuitem"
                  type="button"
                  onClick={() => {
                    setMenuOpen(false);
                    void signOut();
                  }}
                  className="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-[13px] text-danger hover:bg-danger-soft"
                >
                  <LogOut className="size-4" /> Sign out
                </button>
              </div>
            </div>
          )}
        </div>
      </div>

    </header>
  );
}
