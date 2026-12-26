/**
 * DefaultAutocorrector joins every whitespace window before the map
 * lookup. At most 64 tokens are scanned. One more token comes back
 * unchanged, and a long run must not spend its time in those joins.
 */

import { describe, expect, it } from "vitest";
import { DefaultAutocorrector } from "../../src/zyins/reference/Autocorrector";

const MAX_WORDS = 64;
const ATTACK_WORDS = 1500;
const BOUND_MS = 750;

function words(token: string, count: number): string {
  return Array.from({ length: count }, () => token).join(" ");
}

describe("DefaultAutocorrector word limit", () => {
  it("still applies a typo at the word limit", () => {
    const corrector = new DefaultAutocorrector({
      typoMap: new Map([["HYPRTENSION", "HYPERTENSION"]]),
    });
    const text = `${words("hyprtension", 1)} ${words("ok", MAX_WORDS - 1)}`;
    const expected = `${words("HYPERTENSION", 1)} ${words("OK", MAX_WORDS - 1)}`;

    expect(corrector.correct(text, { mode: "submit" })).toBe(expected);
    expect(corrector.clone().correct(text, { mode: "submit" })).toBe(expected);
  });

  it("returns the original text one past the word limit", () => {
    const corrector = new DefaultAutocorrector({
      typoMap: new Map([["ZZ", "FIXED"]]),
    });
    const text = words("zz", MAX_WORDS + 1);

    expect(corrector.correct(text, { mode: "submit" })).toBe(text);
    expect(corrector.correct(text, { mode: "keyup" })).toBe(text);
  });

  it("does not emit onApplied one past the word limit", () => {
    let applied = 0;
    const corrector = new DefaultAutocorrector({
      typoMap: new Map([["ZZ", "FIXED"]]),
      onApplied: () => {
        applied += 1;
      },
    });
    const text = `${words("zz", MAX_WORDS + 1)} `;

    expect(corrector.correct(text, { mode: "submit" })).toBe(text);
    expect(applied).toBe(0);
  });

  it("returns attack-sized input within the time bound when nothing matches", () => {
    const corrector = new DefaultAutocorrector({
      typoMap: new Map([["NOMATCH", "NONE"]]),
    });
    const text = Array.from({ length: ATTACK_WORDS }, () => "zz").join("\t");
    corrector.correct("ok", { mode: "submit" });

    const started = performance.now();
    const got = corrector.correct(text, { mode: "submit" });
    const elapsed = performance.now() - started;

    expect(
      got === text && elapsed < BOUND_MS,
      `attack text rewritten=${got !== text} elapsed_ms=${elapsed.toFixed(0)}`,
    ).toBe(true);
  });
});
