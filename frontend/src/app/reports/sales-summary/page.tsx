import { redirect } from "next/navigation";

/** The sales summary moved into Reports & Analytics; old links keep working. */
export default function Page() {
  redirect("/reports/sales/sales-summary");
}
