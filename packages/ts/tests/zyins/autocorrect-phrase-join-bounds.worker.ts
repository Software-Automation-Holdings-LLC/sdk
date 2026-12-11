/**
 * Child process for the phrase-join bound. Prints one JSON line and exits.
 * The parent kills it if it is still running after the deadline.
 *
 * `reference` loads DefaultAutocorrector from the TypeScript source.
 * `kernel` and `zyins` load the published Isa build (`autocorrector.create`
 * and `zyins.autocorrector`).
 */
import { DefaultAutocorrector } from "../../src/zyins/reference/Autocorrector.ts";

const ATTACK_WORD_COUNT = 4000;
const WORD = "zz";
const PROBE = "hyprtension";
const PROBE_CORRECTED = "HYPERTENSION";

const BUNDLE_JSON = JSON.stringify({
  object: "datasets_catalog",
  data: {
    catalog_version: "fixture-3.0",
    datasets: {
      conditions: { version: "c", item_count: 0, items: [] },
      medications: { version: "m", item_count: 0, items: [] },
      spelling_corrections: {
        version: "s",
        item_count: 1,
        items: [{ id: "spl_001", from: "HYPRTENSION", to: "HYPERTENSION" }],
      },
    },
  },
});

type TMode = "submit" | "keyup";
type TEntry = "reference" | "kernel" | "zyins";
type TShape = "spaces" | "newlines" | "tabs" | "leading-typo";

interface ICorrector {
  correct(text: string, options: { mode: TMode }): string;
}

function attackText(separator: string): string {
  return Array.from({ length: ATTACK_WORD_COUNT }, () => WORD).join(separator);
}

function normalized(): string {
  return Array.from({ length: ATTACK_WORD_COUNT }, () => WORD.toUpperCase()).join(" ");
}

function textFor(shape: TShape): string {
  if (shape === "newlines") return attackText("\n");
  if (shape === "tabs") return attackText("\t");
  if (shape === "leading-typo") return `${PROBE} ${attackText(" ")}`;
  return attackText(" ");
}

async function load(entry: TEntry): Promise<ICorrector> {
  const typoMap = new Map<string, string>([["HYPRTENSION", "HYPERTENSION"]]);
  if (entry === "reference") {
    return new DefaultAutocorrector({ typoMap }).clone();
  }
  const { Isa } = await import("../../dist/zyins/isa.js");
  const { parseEnvelope } = await import("../../dist/zyins/datasets-v3.js");
  const isa = await Isa.withBearer(undefined, undefined, {
    datasets: parseEnvelope(BUNDLE_JSON, undefined),
    transport: () => {
      throw new Error("network was contacted");
    },
  });
  if (entry === "kernel") return isa.autocorrector.create({ typoMap });
  return isa.zyins.autocorrector;
}

function allowed(shape: TShape): string[] {
  const rest = normalized();
  if (shape === "leading-typo") {
    return [`${PROBE_CORRECTED} ${rest}`, `${PROBE.toUpperCase()} ${rest}`];
  }
  return [rest];
}

const entry = process.argv[2] as TEntry;
const mode = process.argv[3] as TMode;
const shape = process.argv[4] as TShape;

try {
  const corrector = await load(entry);
  const probe = corrector.correct(PROBE, { mode: "submit" });
  if (probe !== PROBE_CORRECTED) {
    process.stdout.write(
      `${JSON.stringify({ status: "setup", detail: `spelling map did not correct the probe: ${probe}` })}\n`,
    );
    process.exit(0);
  }
  const result = corrector.correct(textFor(shape), { mode });
  const ok = allowed(shape).includes(result);
  process.stdout.write(`${JSON.stringify({ status: "returned", ok, bytes: result.length })}\n`);
} catch (error: unknown) {
  const name = error instanceof Error ? error.name : "Error";
  process.stdout.write(`${JSON.stringify({ status: "raised", name })}\n`);
}
