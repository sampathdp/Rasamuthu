import type { Metadata } from "next";
import { CategoriesView } from "@/features/masters/masters-views";

export const metadata: Metadata = { title: "Categories" };

export default function Page() {
  return <CategoriesView />;
}
