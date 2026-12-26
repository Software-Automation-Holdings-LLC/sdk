/**
 * Spelling correction must stay bounded for caller-supplied text.
 *
 * `DefaultAutocorrector.correct` walks every contiguous phrase when the
 * typo map is non-empty. Unmatched tokens never short-circuit that walk.
 * These tests fail while the walk is unbounded and pass once correction
 * refuses over-long input or only tests windows up to the longest key.
 */
import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { DefaultAutocorrector } from "../../src/zyins/reference/Autocorrector.ts";

const UNMATCHED_TOKEN = "ZZQX";
const WORD_COUNT = 1500;
const BUDGET_MS = 250;

const typoMap = new Map<string, string>([
  ["HBP", "HIGH BLOOD PRESSURE"],
  ["HIGH BLOOD PRESSURE", "HYPERTENSION"],
]);

describe("phrase scan budget", () => {
  it("returns unmatched submit text within the budget", () => {
    assertUnmatchedWithinBudget("submit");
  });

  it("returns unmatched keyup text within the budget", () => {
    assertUnmatchedWithinBudget("keyup");
  });

  it("still applies the longest typo-map key to an ordinary phrase", () => {
    const corrector = new DefaultAutocorrector({ typoMap });
    assert.equal(
      corrector.correct("patient has high blood pressure today", { mode: "submit" }),
      "PATIENT HAS HYPERTENSION TODAY",
    );
    assert.equal(
      corrector.correct("notes mention hbp", { mode: "submit" }),
      "NOTES MENTION HIGH BLOOD PRESSURE",
    );
  });
});

function assertUnmatchedWithinBudget(mode: "submit" | "keyup"): void {
  const text = Array.from({ length: WORD_COUNT }, () => UNMATCHED_TOKEN).join(" ");
  const corrector = new DefaultAutocorrector({ typoMap });
  const started = performance.now();
  const actual = corrector.correct(text, { mode });
  const elapsed = performance.now() - started;
  assert.ok(
    elapsed < BUDGET_MS,
    `correct(${mode}) took ${elapsed.toFixed(0)}ms for ${WORD_COUNT} unmatched tokens; the phrase walk is still unbounded`,
  );
  assert.equal(actual, text);
}
