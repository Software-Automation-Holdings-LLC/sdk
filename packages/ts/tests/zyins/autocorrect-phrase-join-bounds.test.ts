/**
 * Phrase-join bounds for the condition autocorrector.
 *
 * Four thousand short words are a few kilobytes. `correct` must return the
 * normalized text, or refuse, within two seconds. These tests fail while
 * every span is joined first. Run from `packages/ts`:
 *
 *     npx vitest run tests/zyins/autocorrect-phrase-join-bounds.test.ts
 */
import { spawn } from "node:child_process";
import { once } from "node:events";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const DEADLINE_MS = 2_000;
const ATTACK_WORD_COUNT = 4_000;
const HERE = dirname(fileURLToPath(import.meta.url));
const WORKER = join(HERE, "autocorrect-phrase-join-bounds.worker.ts");
const PACKAGE_ROOT = join(HERE, "../..");

interface IOutcome {
  status: string;
  ok?: boolean;
  detail?: string;
  name?: string;
  bytes?: number;
}

async function runBounded(entry: string, mode: string, shape: string): Promise<IOutcome> {
  const child = spawn(
    process.execPath,
    ["--experimental-strip-types", WORKER, entry, mode, shape],
    { cwd: PACKAGE_ROOT, stdio: ["ignore", "pipe", "pipe"] },
  );
  let stdout = "";
  let stderr = "";
  child.stdout.setEncoding("utf8");
  child.stderr.setEncoding("utf8");
  child.stdout.on("data", (chunk: string) => {
    stdout += chunk;
  });
  child.stderr.on("data", (chunk: string) => {
    stderr += chunk;
  });

  const finished = once(child, "exit");
  const killer = setTimeout(() => {
    child.kill("SIGKILL");
  }, DEADLINE_MS);
  const [code, signal] = (await finished) as [number | null, NodeJS.Signals | null];
  clearTimeout(killer);

  if (signal !== null || code === null) {
    throw new Error(
      `${entry} correct(mode=${mode}, ${shape}) still running after ${DEADLINE_MS}ms ` +
        `on ${ATTACK_WORD_COUNT} words`,
    );
  }
  if (code !== 0) {
    throw new Error(`${entry} worker exited ${code}: ${stderr}`);
  }
  const line = stdout.trim().split("\n").at(-1) ?? "";
  const outcome = JSON.parse(line) as IOutcome;
  if (outcome.status === "setup") {
    throw new Error(outcome.detail ?? "worker setup failed");
  }
  if (outcome.status === "returned" && outcome.ok !== true) {
    throw new Error(`${entry} returned ${outcome.bytes ?? 0} bytes that were not the normalized text`);
  }
  return outcome;
}

describe("autocorrect phrase-join bounds", () => {
  for (const entry of ["reference", "kernel", "zyins"]) {
    for (const mode of ["submit", "keyup"]) {
      it(`${entry} bounds ${mode} on a few thousand short words`, async () => {
        const outcome = await runBounded(entry, mode, "spaces");
        expect(["returned", "raised"]).toContain(outcome.status);
      });
    }
  }

  it("bounds newline-separated words on the zyins autocorrector", async () => {
    const outcome = await runBounded("zyins", "submit", "newlines");
    expect(["returned", "raised"]).toContain(outcome.status);
  });

  it("bounds a leading typo plus an unbounded tail", async () => {
    const outcome = await runBounded("reference", "submit", "leading-typo");
    expect(["returned", "raised"]).toContain(outcome.status);
  });
});
