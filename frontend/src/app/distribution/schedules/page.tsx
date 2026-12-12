import type { Metadata } from "next";
import { RouteScheduleBoardView } from "@/features/routes/assignment-views";

export const metadata: Metadata = { title: "Representative & Vehicle Assignment" };

export default function Page() {
  return <RouteScheduleBoardView />;
}
