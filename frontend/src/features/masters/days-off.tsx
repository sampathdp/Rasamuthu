"use client";

import { X } from "lucide-react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import { DateInput } from "@/components/ui/form";
import { useToast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api/client";
import { useQuery, invalidate } from "@/lib/api/query";
import { PATHS } from "@/lib/api/resources";
import { date } from "@/lib/format";
import { useToday } from "@/lib/use-today";

interface DaysOff {
  tracking_start: string;
  tracking_end: string;
  days_off: { date: string; note: string | null }[];
}

/** Days on which a representative is not working, so their location is not tracked. */
export function RepresentativeDaysOff({ representativeId, canManage }: { representativeId: string; canManage: boolean }) {
  const path = `${PATHS.reps}/${representativeId}/days-off`;
  const query = useQuery(path, async () => (await api.get<{ data: DaysOff }>(path)).data);
  const today = useToday();
  const toast = useToast();
  const [day, setDay] = useState("");
  const [busy, setBusy] = useState(false);

  const run = async (change: () => Promise<unknown>) => {
    setBusy(true);
    try {
      await change();
      invalidate(path);
      setDay("");
    } catch (err) {
      toast.error("Day off not saved", errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const info = query.data;

  return (
    <section className="space-y-3">
      <div>
        <h3 className="font-medium">Days off</h3>
        <p className="text-[12px] text-fg-muted">
          {info ? `Location is tracked daily from ${info.tracking_start} to ${info.tracking_end}, except on these dates.` : query.error ? errorMessage(query.error) : "Loading…"}
        </p>
      </div>
      {canManage && (
        <div className="flex gap-2">
          <DateInput aria-label="Day off date" value={day} min={today || undefined} onChange={(e) => setDay(e.target.value)} />
          <Button disabled={!day || busy} onClick={() => void run(() => api.post(path, { date: day }))}>
            Add day off
          </Button>
        </div>
      )}
      {info && info.days_off.length === 0 && <p className="text-fg-muted">No days off planned.</p>}
      <ul className="space-y-1">
        {info?.days_off.map((d) => (
          <li key={d.date} className="flex items-center justify-between gap-2">
            <span className="tnum">
              {date(d.date)}
              {d.date === today && " (today)"}
            </span>
            {canManage && (
              <Button icon={X} disabled={busy} aria-label={`Remove day off ${date(d.date)}`} onClick={() => void run(() => api.del(`${path}/${d.date}`))}>
                Remove
              </Button>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}
