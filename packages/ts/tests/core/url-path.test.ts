import { describe, expect, it } from "vitest";
import { isPathSegment, pathSegment } from "../../src/core/internal/urlPath";

describe("pathSegment", () => {
  it.each([
    ["case_abc", "case_abc"],
    ["Mutual of Omaha", "Mutual%20of%20Omaha"],
    ["case?x=1", "case%3Fx%3D1"],
    ["case#frag", "case%23frag"],
    ["%2e%2e", "%252e%252e"],
    ["...", "..."],
  ])("escapes the single segment %j as %j", (value, expected) => {
    expect(isPathSegment(value)).toBe(true);
    expect(pathSegment(value)).toBe(expected);
  });

  it.each(["", ".", "..", "a/b", "/", "/v1/licenses", "../licenses", "%2e%2e/v1"])(
    "refuses %j, which is not one segment",
    (value) => {
      expect(isPathSegment(value)).toBe(false);
      expect(() => pathSegment(value)).toThrow("is not a single URL path segment");
    },
  );
});
