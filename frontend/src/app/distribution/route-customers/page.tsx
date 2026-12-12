import type { Metadata } from "next";
import { CustomerRouteAssignmentView } from "@/features/routes/assignment-views";

export const metadata: Metadata = { title: "Customer Route Assignment" };

export default function Page() {
  return <CustomerRouteAssignmentView />;
}
