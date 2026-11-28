import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { clientIpFromHeaders, ssrApiHeaders } from "../lib/server/ssr-headers.ts";

const headers = (values: Record<string, string>) => (name: string) => values[name] ?? null;

describe("ssrApiHeaders", () => {
  it("sends nothing when the shared key is not configured", () => {
    assert.deepEqual(ssrApiHeaders(undefined, true, headers({ "x-forwarded-for": "203.0.113.7" })), {});
    assert.deepEqual(ssrApiHeaders("   ", true, headers({ "x-forwarded-for": "203.0.113.7" })), {});
  });

  it("identifies the server but not the visitor on cached requests", () => {
    assert.deepEqual(ssrApiHeaders("secret", false, headers({ "x-forwarded-for": "203.0.113.7" })), { "X-SSR-Key": "secret" });
  });

  it("forwards the address added by the nearest proxy on uncached requests", () => {
    assert.deepEqual(ssrApiHeaders("secret", true, headers({ "x-forwarded-for": "6.6.6.6, 198.51.100.4" })), {
      "X-SSR-Key": "secret",
      "X-SSR-Client-IP": "198.51.100.4",
    });
  });

  it("omits the visitor address when no request headers are available", () => {
    assert.deepEqual(ssrApiHeaders("secret", true, null), { "X-SSR-Key": "secret" });
  });
});

describe("clientIpFromHeaders", () => {
  it("ignores a spoofable x-real-ip unless it is the configured trusted header", () => {
    const values = headers({ "x-real-ip": "6.6.6.6", "x-forwarded-for": "198.51.100.4" });
    assert.equal(clientIpFromHeaders(values), "198.51.100.4");
    assert.equal(clientIpFromHeaders(values, "X-Real-IP"), "6.6.6.6");
  });

  it("prefers the configured trusted header", () => {
    assert.equal(
      clientIpFromHeaders(headers({ "cf-connecting-ip": "203.0.113.9", "x-forwarded-for": "198.51.100.4" }), "cf-connecting-ip"),
      "203.0.113.9",
    );
  });

  it("accepts IPv6 addresses", () => {
    assert.equal(clientIpFromHeaders(headers({ "x-forwarded-for": "2001:db8::1" })), "2001:db8::1");
  });

  it("rejects values that are not addresses", () => {
    assert.equal(clientIpFromHeaders(headers({ "x-forwarded-for": "unknown" }), "x-real-ip"), null);
    assert.equal(clientIpFromHeaders(headers({ "x-real-ip": "evil<script>" }), "x-real-ip"), null);
  });
});
