import type { Metadata } from "next";
import { RoutesView } from "@/features/routes/routes-view";

export const metadata: Metadata = { title: "Route Management" };

export default function Page() {
  return <RoutesView />;
}
