"use client";

import { useEffect, useState, type ReactNode } from "react";
import { useRouter } from "next/navigation";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";

const MARGIN_MS = 60_000;

function firstSeenAt(storageKey: string): number {
  const now = Date.now();
  try {
    const stored = Number(window.sessionStorage.getItem(storageKey));
    if (Number.isFinite(stored) && stored > 0) return stored;
    window.sessionStorage.setItem(storageKey, String(now));
  } catch {
    return now;
  }
  return now;
}

export function SignedUrlGate({
  urlKey,
  ttlSeconds,
  children,
}: {
  urlKey: string;
  ttlSeconds: number;
  children: ReactNode;
}) {
  const router = useRouter();
  const [checked, setChecked] = useState<{ key: string; fresh: boolean } | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const fresh = Date.now() - firstSeenAt(`charbook:signed:${urlKey}`) < ttlSeconds * 1000 - MARGIN_MS;
      setChecked({ key: urlKey, fresh });
      if (!fresh) router.refresh();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [urlKey, ttlSeconds, router]);

  if (checked?.key === urlKey && checked.fresh) {
    return <>{children}</>;
  }

  return (
    <div className="flex min-h-[60dvh] flex-col items-center justify-center gap-3">
      <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
      {checked?.key === urlKey && !checked.fresh && (
        <Button variant="ghost" size="sm" onClick={() => window.location.reload()}>
          Recargar
        </Button>
      )}
    </div>
  );
}
