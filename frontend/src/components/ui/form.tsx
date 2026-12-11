"use client";

import { ChevronDown, CircleAlert, Search, X, type LucideIcon } from "lucide-react";
import {
  useId,
  type InputHTMLAttributes,
  type ReactNode,
  type SelectHTMLAttributes,
  type TextareaHTMLAttributes,
} from "react";
import { cn } from "@/lib/cn";

/* 16px text on phones stops iOS zooming into the field; taller boxes give a bigger touch target. */
const control =
  "w-full min-w-0 rounded-lg border bg-surface text-base text-fg shadow-xs placeholder:text-fg-subtle transition-[color,border-color,box-shadow] duration-150 sm:text-sm " +
  "focus:outline-none focus:ring-3 focus:ring-accent/20 focus:border-accent disabled:cursor-not-allowed disabled:bg-surface-2 disabled:text-fg-muted disabled:shadow-none";

const controlBorder = (invalid?: boolean) =>
  invalid ? "border-danger bg-danger-soft/40 focus:ring-danger/20 focus:border-danger" : "border-border-strong enabled:hover:border-fg-subtle/60";

const controlHeight = "h-10 sm:h-9";

/** Column spans for a Field inside a FormSection grid. They follow the section's width, not the window's. */
const spanClass = { 2: "@md:col-span-2", 3: "@md:col-span-2 @xl:col-span-3", full: "col-span-full" } as const;

/** Label + control + error/hint. Pass the generated id to the control through `children(id)`. */
export function Field({
  label,
  required,
  error,
  hint,
  span,
  className,
  children,
}: {
  label: ReactNode;
  required?: boolean;
  error?: string;
  hint?: ReactNode;
  /** Columns to cover inside a FormSection grid. */
  span?: keyof typeof spanClass;
  className?: string;
  children: (props: { id: string; "aria-invalid"?: boolean; "aria-describedby"?: string }) => ReactNode;
}) {
  const id = useId();
  const msgId = `${id}-msg`;
  return (
    <div className={cn("flex min-w-0 flex-col gap-1.5", span && spanClass[span], className)}>
      <label htmlFor={id} className="text-[13px] font-medium leading-5 text-fg">
        {label}
        {required && (
          <span className="ml-0.5 text-danger" aria-hidden>
            *
          </span>
        )}
      </label>
      {children({ id, "aria-invalid": error ? true : undefined, "aria-describedby": error || hint ? msgId : undefined })}
      {error ? (
        <p id={msgId} className="flex items-start gap-1.5 text-[12px] leading-4 text-danger" role="alert">
          <CircleAlert className="mt-px size-3.5 shrink-0" aria-hidden />
          {error}
        </p>
      ) : hint ? (
        <p id={msgId} className="text-[12px] leading-4 text-fg-subtle">
          {hint}
        </p>
      ) : null}
    </div>
  );
}

export function Input({ className, invalid, ...rest }: InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }) {
  return <input className={cn(control, controlBorder(invalid || rest["aria-invalid"] === true), controlHeight, "px-3", className)} {...rest} />;
}

/** Numeric input that reports NaN for an empty box so validation can flag it. */
export function NumberInput({
  value,
  onValueChange,
  className,
  invalid,
  min = 0,
  step = "any",
  ...rest
}: Omit<InputHTMLAttributes<HTMLInputElement>, "value" | "onChange" | "type"> & {
  value: number;
  onValueChange: (n: number) => void;
  invalid?: boolean;
}) {
  return (
    <input
      type="number"
      inputMode="decimal"
      min={min}
      step={step}
      value={Number.isFinite(value) ? value : ""}
      onChange={(e) => onValueChange(e.target.value === "" ? NaN : Number(e.target.value))}
      onFocus={(e) => e.target.select()}
      className={cn(control, controlBorder(invalid || rest["aria-invalid"] === true), controlHeight, "px-3 text-right tnum", className)}
      {...rest}
    />
  );
}

export function Textarea({ className, invalid, ...rest }: TextareaHTMLAttributes<HTMLTextAreaElement> & { invalid?: boolean }) {
  return <textarea className={cn(control, controlBorder(invalid || rest["aria-invalid"] === true), "min-h-[76px] px-3 py-2", className)} {...rest} />;
}

export function Select({
  className,
  invalid,
  children,
  ...rest
}: SelectHTMLAttributes<HTMLSelectElement> & { invalid?: boolean }) {
  return (
    <div className="relative min-w-0">
      <select
        className={cn(control, controlBorder(invalid || rest["aria-invalid"] === true), controlHeight, "cursor-pointer appearance-none truncate pl-3 pr-9 disabled:cursor-not-allowed", className)}
        {...rest}
      >
        {children}
      </select>
      <ChevronDown className="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-fg-subtle" aria-hidden />
    </div>
  );
}

export function DateInput({ className, invalid, ...rest }: Omit<InputHTMLAttributes<HTMLInputElement>, "type"> & { invalid?: boolean }) {
  return <input type="date" className={cn(control, controlBorder(invalid || rest["aria-invalid"] === true), controlHeight, "px-3 tnum", className)} {...rest} />;
}

export function SearchInput({
  value,
  onChange,
  placeholder = "Search…",
  className,
  label = "Search",
}: {
  value: string;
  onChange: (v: string) => void;
  placeholder?: string;
  className?: string;
  label?: string;
}) {
  return (
    <div className={cn("relative", className)}>
      <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-fg-subtle" aria-hidden />
      <input
        type="search"
        aria-label={label}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        placeholder={placeholder}
        className={cn(control, controlBorder(), controlHeight, "pl-8 pr-8 [&::-webkit-search-cancel-button]:hidden")}
      />
      {value && (
        <button
          type="button"
          onClick={() => onChange("")}
          aria-label="Clear search"
          className="absolute right-1.5 top-1/2 grid size-6 -translate-y-1/2 place-items-center rounded text-fg-subtle hover:bg-surface-2 hover:text-fg"
        >
          <X className="size-3.5" />
        </button>
      )}
    </div>
  );
}

const sectionColumns = {
  1: "",
  2: "@md:grid-cols-2",
  3: "@md:grid-cols-2 @xl:grid-cols-3",
  4: "@md:grid-cols-2 @xl:grid-cols-3 @3xl:grid-cols-4",
} as const;

/**
 * A titled group of fields laid out on a responsive grid. The grid reacts to the width of the section itself,
 * so the same form fills a narrow dialog, a wide dialog or a phone screen. Put Fields straight inside it and
 * widen one with `span`; sections after the first are separated by a rule.
 */
export function FormSection({
  title,
  description,
  icon: Icon,
  columns = 2,
  className,
  children,
}: {
  title: string;
  description?: ReactNode;
  icon?: LucideIcon;
  columns?: keyof typeof sectionColumns;
  className?: string;
  children: ReactNode;
}) {
  const id = useId();
  return (
    <section
      role="group"
      aria-labelledby={id}
      className={cn("@container min-w-0 border-border not-first-of-type:border-t not-first-of-type:pt-6", className)}
    >
      <div className="mb-4 flex items-start gap-3">
        {Icon && (
          <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-accent-soft text-accent" aria-hidden>
            <Icon className="size-4" />
          </span>
        )}
        <div className="min-w-0 pt-px">
          <h3 id={id} className="text-[14px] font-semibold leading-5 text-fg">
            {title}
          </h3>
          {description && <p className="mt-0.5 text-[13px] leading-5 text-fg-muted">{description}</p>}
        </div>
      </div>
      <div className={cn("grid grid-cols-1 gap-x-4 gap-y-5", sectionColumns[columns])}>{children}</div>
    </section>
  );
}

/**
 * The save / cancel row at the end of a form rendered inside a Dialog body. It stays pinned to the bottom
 * of the dialog while the form scrolls; on phones the buttons stack full-width with the main action on top.
 */
export function FormActions({ children, className }: { children: ReactNode; className?: string }) {
  return (
    <div
      className={cn(
        "sticky -bottom-5 z-10 -mx-4 -mb-5 mt-8 flex flex-col-reverse gap-2 border-t border-border bg-surface/95 px-4 py-3 backdrop-blur-sm",
        "sm:-mx-6 sm:flex-row sm:items-center sm:justify-end sm:px-6 [&>button]:w-full sm:[&>button]:w-auto",
        className,
      )}
    >
      {children}
    </div>
  );
}

export function Toggle({
  checked,
  onChange,
  label,
  description,
  disabled,
  className,
}: {
  checked: boolean;
  onChange: (v: boolean) => void;
  label: string;
  description?: string;
  disabled?: boolean;
  className?: string;
}) {
  return (
    <label
      className={cn(
        "flex min-w-0 items-start gap-3 rounded-lg border p-3 transition-colors",
        checked ? "border-accent-line bg-accent-soft" : "border-border bg-surface",
        disabled ? "cursor-not-allowed opacity-60" : "cursor-pointer hover:border-border-strong",
        className,
      )}
    >
      <button
        type="button"
        role="switch"
        aria-checked={checked}
        disabled={disabled}
        onClick={() => onChange(!checked)}
        className={cn(
          "relative mt-0.5 inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors",
          checked ? "bg-accent" : "bg-border-strong",
        )}
      >
        <span className={cn("inline-block size-4 rounded-full bg-white shadow transition-transform", checked ? "translate-x-4.5" : "translate-x-0.5")} />
      </button>
      <span className="min-w-0">
        <span className="block text-[13px] font-medium leading-5 text-fg">{label}</span>
        {description && <span className="block text-[12px] leading-4 text-fg-muted">{description}</span>}
      </span>
    </label>
  );
}
