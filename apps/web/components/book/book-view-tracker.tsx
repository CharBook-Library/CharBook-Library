"use client";

import { useEffect, useRef } from "react";
import { useRouter } from "next/navigation";
import { apiClient } from "@/lib/api-client";
import { getClientToken } from "@/lib/auth";
import { getVisitorId, hasAnalyticsConsent } from "@/lib/cookie-consent";

const VIEW_PREFIX = "charbook:viewed-book:";
const SESSION_MS = 30 * 60 * 1000;

export function BookViewTracker({ slug }: { slug: string }) {
  const router = useRouter();
  const trackedRef = useRef(false);

  useEffect(() => {
    if (trackedRef.current || !slug || !hasAnalyticsConsent()) return;

    const signedIn = Boolean(getClientToken());
    const visitorKey = signedIn ? null : getVisitorId();
    if (!signedIn && !visitorKey) return;

    trackedRef.current = true;
    const storageKey = `${VIEW_PREFIX}${slug}`;
    const now = Date.now();

    try {
      const lastTracked = Number(window.localStorage.getItem(storageKey) ?? 0);
      if (lastTracked > 0 && now - lastTracked < SESSION_MS) return;
    } catch {
      trackedRef.current = true;
    }

    apiClient
      .post(`/books/${encodeURIComponent(slug)}/view`, visitorKey ? { visitor_key: visitorKey } : {})
      .then((response) => {
        try {
          window.localStorage.setItem(storageKey, String(now));
        } catch {
          trackedRef.current = true;
        }

        if (response.data?.data?.unique_counted) {
          router.refresh();
        }
      })
      .catch(() => {
        trackedRef.current = false;
      });
  }, [router, slug]);

  return null;
}
