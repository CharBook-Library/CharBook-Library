import { type NextRequest, NextResponse } from "next/server";
import {
  OAUTH_RETURN_COOKIE,
  OAUTH_STATE_COOKIE,
  TOKEN_COOKIE,
  TOKEN_MAX_AGE,
} from "@/lib/auth";
import { safeLocalReturnPath } from "@/lib/server/oauth-policy";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

function redirectAfterOAuth(destination: URL): NextResponse {
  const response = NextResponse.redirect(destination);
  response.cookies.delete(OAUTH_STATE_COOKIE);
  response.cookies.delete(OAUTH_RETURN_COOKIE);
  response.headers.set("Cache-Control", "no-store");
  response.headers.set("Referrer-Policy", "no-referrer");
  return response;
}

function failed(origin: string): NextResponse {
  return redirectAfterOAuth(new URL("/login?error=oauth_failed", origin));
}

export async function GET(request: NextRequest) {
  const { searchParams, origin } = request.nextUrl;
  const [code, ...extraCodes] = searchParams.getAll("code");
  const clientState = request.cookies.get(OAUTH_STATE_COOKIE)?.value;
  const returnPath = safeLocalReturnPath(request.cookies.get(OAUTH_RETURN_COOKIE)?.value);

  if (
    searchParams.has("token") || searchParams.has("error") ||
    extraCodes.length > 0 || code?.length !== 64 || /[^A-Za-z0-9]/.test(code) ||
    clientState?.length !== 43 || /[^A-Za-z0-9_-]/.test(clientState)
  ) {
    return failed(origin);
  }

  let result: unknown;
  try {
    const exchange = await fetch(API_URL.replace(/\/+$/, "") + "/api/auth/oauth/exchange", {
      method: "POST",
      headers: { Accept: "application/json", "Content-Type": "application/json" },
      body: JSON.stringify({ code, client_state: clientState }),
      cache: "no-store",
      redirect: "error",
      signal: AbortSignal.timeout(15_000),
    });

    if (!exchange.ok) return failed(origin);
    result = await exchange.json();
  } catch {
    return failed(origin);
  }

  if (result === null || typeof result !== "object") return failed(origin);

  if ("two_factor_required" in result) {
    if (
      result.two_factor_required !== true ||
      !("challenge" in result) || typeof result.challenge !== "string" || !result.challenge ||
      !("methods" in result) || !Array.isArray(result.methods) ||
      !result.methods.every((method: unknown) => typeof method === "string")
    ) {
      return failed(origin);
    }

    const destination = new URL("/login", origin);
    destination.searchParams.set("oauth_challenge", result.challenge);
    destination.searchParams.set("oauth_methods", result.methods.join(","));
    destination.searchParams.set("next", returnPath);
    return redirectAfterOAuth(destination);
  }

  if (!("token" in result) || typeof result.token !== "string" || !result.token.trim()) {
    return failed(origin);
  }

  const response = redirectAfterOAuth(new URL(returnPath, origin));
  response.cookies.set({
    name: TOKEN_COOKIE,
    value: result.token,
    path: "/",
    maxAge: TOKEN_MAX_AGE,
    sameSite: "lax",
    httpOnly: false,
    secure: process.env.NODE_ENV === "production" || request.nextUrl.protocol === "https:",
    priority: "high",
  });
  return response;
}
