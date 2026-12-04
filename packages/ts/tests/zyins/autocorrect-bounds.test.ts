/**
 * Spec for the cubic n-gram join in autocorrect.
 *
 * A non-empty typo map makes `correct` slice and join every contiguous
 * span. A few thousand short words must not do that work. These tests
 * fail until the word count, the input length, and the n-gram width are
 * capped before those joins. Past a cap, either the normalized text or a
 * validation error is acceptable. A multi-word catalog key must still
 * correct, so the width cap has to follow the longest key rather than
 * dropping phrases.
 */

import { describe, expect, it } from "vitest";
import { parseEnvelope } from "../../src/zyins/datasets-v3";
import { Isa } from "../../src/zyins/isa";
import { DefaultAutocorrector } from "../../src/zyins/reference/Autocorrector";

const ATTACK_WORD_COUNT = 1600;
const MAX_ATTACK_MS = 400;

const PHRASE_TYPO = "HIGH BLOOD PRESURE";
const PHRASE_FIX = "HIGH BLOOD PRESSURE";
const WORD_TYPO = "HYPRTENSION";
const WORD_FIX = "HYPERTENSION";

const attackText = (): string => Array.from({ length: ATTACK_WORD_COUNT }, () => "aa").join(" ");

const explodingTransport = (): never => {
  throw new Error("network was contacted");
};

const elapsedMs = (run: () => void): number => {
  const started = performance.now();
  try {
    run();
  } catch (err) {
    if (!(err instanceof Error)) throw err;
  }
  return performance.now() - started;
};

const expectBounded = (run: () => void): void => {
  const ms = elapsedMs(run);
  expect(ms).toBeLessThan(MAX_ATTACK_MS);
};

describe("autocorrect bounds", () => {
  it("keeps isa.zyins.autocorrector.correct bounded after the spelling table loads", async () => {
    const bundle = parseEnvelope(
      JSON.stringify({
        data: {
          catalog_version: "bounds",
          datasets: {
            spelling_corrections: {
              version: "s1",
              item_count: 1,
              items: [{ id: "spl", name: PHRASE_TYPO, from: PHRASE_TYPO, to: PHRASE_FIX }],
            },
          },
        },
      }),
      undefined,
    );
    const isa = await Isa.withBearer(undefined, undefined, {
      datasets: bundle,
      transport: explodingTransport,
    });

    expect(isa.zyins.autocorrector.correct("high blood presure", { mode: "submit" })).toBe(PHRASE_FIX);

    expectBounded(() => {
      isa.zyins.autocorrector.correct(attackText(), { mode: "submit" });
    });
  }, 60_000);

  it("keeps isa.autocorrector.create().correct bounded in keyup mode", async () => {
    const isa = await Isa.withBearer(undefined, undefined, {
      datasets: parseEnvelope(
        JSON.stringify({
          data: {
            catalog_version: "bounds-kernel",
            datasets: {
              spelling_corrections: {
                version: "s1",
                item_count: 1,
                items: [{ id: "spl", name: WORD_TYPO, from: WORD_TYPO, to: WORD_FIX }],
              },
            },
          },
        }),
        undefined,
      ),
      transport: explodingTransport,
    });
    const corrector = isa.autocorrector.create({
      typoMap: new Map([[WORD_TYPO, WORD_FIX]]),
    });

    expect(corrector.correct("hyprtension", { mode: "keyup" })).toBe(WORD_FIX);
    expect(corrector.clone().correct("hyprtension", { mode: "submit" })).toBe(WORD_FIX);

    expectBounded(() => {
      corrector.correct(attackText(), { mode: "keyup" });
    });
  }, 60_000);

  it("keeps DefaultAutocorrector.correct bounded when the longest key is one word", () => {
    const corrector = new DefaultAutocorrector({
      typoMap: new Map([[WORD_TYPO, WORD_FIX]]),
    });

    expect(corrector.correct("hyprtension", { mode: "submit" })).toBe(WORD_FIX);
    expectBounded(() => {
      corrector.correct(attackText(), { mode: "submit" });
    });
  }, 60_000);
});
