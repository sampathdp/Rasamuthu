import { Compass } from "lucide-react";
import { ButtonLink } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/states";

export default function NotFound() {
  return (
    <div className="rounded-xl border border-border bg-surface">
      <EmptyState
        icon={Compass}
        title="Page not found"
        description="This screen is not part of the Wellawaya ERP prototype."
        action={<ButtonLink href="/" variant="primary">Go to dashboard</ButtonLink>}
      />
    </div>
  );
}
