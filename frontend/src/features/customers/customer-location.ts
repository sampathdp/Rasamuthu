import type { Customer } from "@/lib/api/types";

/** The saved shop position as [latitude, longitude], or null when none is usable. */
export function locationOf(c: Customer): [number, number] | null {
  if (!c.latitude || !c.longitude) return null;
  const lat = Number(c.latitude);
  const lng = Number(c.longitude);
  // 0,0 is what an empty import cell or a failed GPS reading leaves behind.
  if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180 || (lat === 0 && lng === 0)) return null;
  return [lat, lng];
}

export const cityOf = (c: Customer) => c.addresses?.find((a) => a.is_default)?.city ?? c.addresses?.[0]?.city ?? "";
