import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { formatCountdown, secondsUntil } from "../lib/countdown.ts";

describe("formatCountdown", () => {
  it("formats seconds under a minute as m:ss", () => {
    assert.equal(formatCountdown(0), "0:00");
    assert.equal(formatCountdown(9), "0:09");
    assert.equal(formatCountdown(45), "0:45");
  });

  it("formats minutes as m:ss", () => {
    assert.equal(formatCountdown(60), "1:00");
    assert.equal(formatCountdown(125), "2:05");
    assert.equal(formatCountdown(1800), "30:00");
  });

  it("adds hours once the wait reaches an hour", () => {
    assert.equal(formatCountdown(3600), "1:00:00");
    assert.equal(formatCountdown(3725), "1:02:05");
    assert.equal(formatCountdown(82251), "22:50:51");
  });

  it("never shows negative or fractional values", () => {
    assert.equal(formatCountdown(-5), "0:00");
    assert.equal(formatCountdown(0.2), "0:01");
  });
});

describe("secondsUntil", () => {
  it("rounds up the remaining time and clamps at zero", () => {
    assert.equal(secondsUntil(10_000, 0), 10);
    assert.equal(secondsUntil(10_001, 0), 11);
    assert.equal(secondsUntil(5_000, 9_000), 0);
  });
});
