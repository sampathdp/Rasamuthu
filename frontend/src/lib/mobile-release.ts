"use client";

import { useQuery } from "@/lib/api/query";

/**
 * Where the deploy workflow publishes the Android build: the "Publish Android app" job uploads
 * the APK and latest.json to the Laravel public folder, which the web server serves as plain files.
 */
export const MOBILE_DOWNLOADS_PATH = process.env.NEXT_PUBLIC_MOBILE_DOWNLOADS_PATH ?? "/backend/downloads/mobile";

/** latest.json, written by the deploy workflow next to the APK. */
export interface MobileRelease {
  /** Same format the app reports as a device's app_version, e.g. "1.0.0+42". */
  version: string;
  version_name: string;
  version_code: number;
  file: string;
  size: number;
  sha256: string;
  built_at: string;
  commit: string;
}

async function fetchLatestRelease(): Promise<MobileRelease | null> {
  const response = await fetch(`${MOBILE_DOWNLOADS_PATH}/latest.json`, { cache: "no-store" });
  if (response.status === 404) return null;
  if (!response.ok) throw new Error(`Could not read the mobile app release (HTTP ${response.status}).`);
  return (await response.json()) as MobileRelease;
}

/** The latest published Android build, or null when none has been published yet. */
export function useLatestMobileRelease() {
  return useQuery<MobileRelease | null>("mobile-app:latest", fetchLatestRelease);
}

/** Path of the APK file for a release, on this site. */
export function mobileReleaseUrl(release: MobileRelease): string {
  return `${MOBILE_DOWNLOADS_PATH}/${release.file}`;
}
