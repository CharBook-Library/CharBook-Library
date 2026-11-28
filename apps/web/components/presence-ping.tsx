"use client";

import { useEffect } from "react";
import { apiClient } from "@/lib/api-client";
import { getClientToken } from "@/lib/auth";
import { getVisitorId, hasAnalyticsConsent } from "@/lib/cookie-consent";

const PING_INTERVAL_MS = 60_000;

export function PresencePing() {
  useEffect(() => {
    let stopped = false;

    const ping = () => {
      if (stopped || document.visibilityState !== "visible" || !hasAnalyticsConsent()) return;
      const signedIn = Boolean(getClientToken());
      const visitorKey = signedIn ? null : getVisitorId();
      if (!signedIn && !visitorKey) return;

      apiClient
        .post("/presence/ping", visitorKey ? { visitor_key: visitorKey } : {})
        .catch(() => undefined);
    };

    ping();
    const interval = setInterval(ping, PING_INTERVAL_MS);

    const onVisible = () => {
      if (document.visibilityState === "visible") ping();
    };
    document.addEventListener("visibilitychange", onVisible);

    return () => {
      stopped = true;
      clearInterval(interval);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, []);

  return null;
}
