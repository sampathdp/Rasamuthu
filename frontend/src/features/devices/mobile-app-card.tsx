"use client";

import { Copy, Download, Smartphone } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Notice } from "@/components/ui/states";
import { useToast } from "@/components/ui/toast";
import { useQuery } from "@/lib/api/query";
import { dateTime } from "@/lib/format";

/**
 * Where the deploy workflow publishes the Android build: the "Publish mobile app" job uploads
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

function megabytes(bytes: number): string {
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

/** Download card for the representatives' Android app, built and published by the deploy workflow. */
export function MobileAppCard() {
  const release = useLatestMobileRelease();
  const toast = useToast();
  const latest = release.data;
  const fileUrl = latest ? `${MOBILE_DOWNLOADS_PATH}/${latest.file}` : null;

  async function copyLink() {
    if (!fileUrl) return;
    try {
      await navigator.clipboard.writeText(new URL(fileUrl, window.location.origin).toString());
      toast.success("Link copied", "Send it to a representative and open it on the phone to install.");
    } catch {
      toast.error("Could not copy the link", "Copy it from the address shown on the card instead.");
    }
  }

  return (
    <Card className="mb-4">
      <CardHeader
        title="Android app"
        description="Install on representatives' phones. A new build is published automatically whenever the mobile app changes."
        actions={
          latest && fileUrl ? (
            <>
              <Button icon={Copy} size="sm" onClick={() => void copyLink()}>
                Copy link
              </Button>
              <a
                href={fileUrl}
                download={latest.file}
                className="inline-flex h-8 items-center justify-center gap-2 rounded-lg bg-accent px-3 text-[13px] font-medium text-on-accent shadow-sm hover:bg-accent-hover"
              >
                <Download className="size-4 shrink-0" aria-hidden />
                Download APK
              </a>
            </>
          ) : null
        }
      />
      <CardBody>
        {release.loading && !latest ? (
          <p className="text-[13px] text-fg-muted">Checking for the latest build…</p>
        ) : release.error ? (
          <Notice tone="warning" title="The latest build could not be checked">
            {release.error instanceof Error ? release.error.message : "Try again later."}
          </Notice>
        ) : !latest || !fileUrl ? (
          <Notice tone="info" title="No build published yet">
            The app is published by the deploy workflow the first time the mobile app changes, or when the workflow is run with
            &quot;Build mobile app&quot; ticked.
          </Notice>
        ) : (
          <div className="flex flex-wrap items-start gap-x-8 gap-y-3 text-[13px]">
            <div className="flex items-center gap-2">
              <Smartphone className="size-4 text-fg-muted" aria-hidden />
              <span className="font-medium text-fg">Version {latest.version}</span>
              <Badge tone="success">Latest</Badge>
            </div>
            <div className="text-fg-muted">
              Published <span className="text-fg">{dateTime(latest.built_at)}</span>
            </div>
            <div className="text-fg-muted">
              Size <span className="text-fg">{megabytes(latest.size)}</span>
            </div>
            <div className="min-w-0 basis-full text-fg-muted">
              On the phone, open <span className="break-all font-mono text-[12px] text-fg">{fileUrl}</span>{" "}
              on this site, allow installs from the browser when Android asks, and install. Updating keeps the phone&apos;s data and
              registration.
            </div>
          </div>
        )}
      </CardBody>
    </Card>
  );
}
