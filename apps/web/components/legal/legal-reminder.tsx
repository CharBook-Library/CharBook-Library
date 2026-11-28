"use client";

import { useSyncExternalStore } from "react";
import { usePathname } from "next/navigation";
import { FileCheck2, X } from "lucide-react";
import { useAuth } from "@/hooks/use-auth";
import {
  hasDeferredSignup,
  isLegalDialogOpen,
  isLegalPath,
  isReminderSnoozed,
  openLegalDialog,
  pendingDocumentsLabel,
  snoozeReminder,
  subscribeLegalDialog,
  subscribeLegalPrefs,
} from "@/lib/legal-prompt";

export function LegalReminder() {
  const { user } = useAuth();
  const pathname = usePathname();
  const userId = user?.id;
  const pending = user?.legal_pending ?? [];

  const snoozed = useSyncExternalStore(
    subscribeLegalPrefs,
    () => (userId ? isReminderSnoozed(userId) : true),
    () => true,
  );
  const deferred = useSyncExternalStore(
    subscribeLegalPrefs,
    () => (userId ? hasDeferredSignup(userId) : false),
    () => false,
  );
  const dialogOpen = useSyncExternalStore(subscribeLegalDialog, isLegalDialogOpen, () => false);

  if (!userId || pending.length === 0 || snoozed || dialogOpen || isLegalPath(pathname)) return null;
  if (user?.legal_first_time && !deferred) return null;

  const label = pendingDocumentsLabel(pending);
  const message = user?.legal_first_time ? `Te falta aceptar ${label}.` : `Actualizamos ${label}.`;

  return (
    <div role="status" className="border-b border-primary/20 bg-primary/10">
      <div className="mx-auto flex max-w-7xl items-center gap-2 px-4 py-1.5 md:gap-3 md:px-6">
        <FileCheck2 className="h-4 w-4 shrink-0 text-primary" aria-hidden />
        <p className="min-w-0 flex-1 text-xs leading-snug text-foreground/90 md:text-sm">{message}</p>
        <button
          type="button"
          onClick={openLegalDialog}
          className="shrink-0 rounded-md px-2.5 py-1 text-xs font-semibold text-primary hover:bg-primary/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/50 md:text-sm"
        >
          Revisar
        </button>
        <button
          type="button"
          onClick={() => snoozeReminder(userId)}
          aria-label="Recordármelo más tarde"
          title="Recordármelo más tarde"
          className="shrink-0 rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/50"
        >
          <X className="h-4 w-4" aria-hidden />
        </button>
      </div>
    </div>
  );
}
