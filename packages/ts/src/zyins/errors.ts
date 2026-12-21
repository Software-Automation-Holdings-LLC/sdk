/**
 * Typed error funnel.
 *
 * The ZyINS API speaks two error dialects in flight today:
 *
 * 1. Modern ProblemDetails (RFC 7807) — the future. Returned by the new
 *    Connect-RPC v1 endpoints.
 * 2. Legacy ERR_* magic strings — returned by the licensing CGI as raw
 *    text/plain. bpp2.0's `useSoftwareActivator.js` switches on each code
 *    rather than the raw string.
 *
 * `fromHttpResponse` parses the status + body and returns the right
 * `IsaApiError` subclass; the caller switches on `error.code` — never on HTTP
 * status, never on message text. Every error descends from the single
 * `IsaError` base (apiError.ts), so a consumer catches once and dispatches on
 * `code`. This is the "legacy error formats are absorbed" invariant from
 * ADR-035.
 */

import { isProblemDetails, type ProblemDetails } from "../core/index.js";
import {
  IsaApiError,
  IsaIdempotencyConflictError,
  IsaLicenseError,
  type IsaLicenseErrorCode,
  IsaRateLimitError,
  IsaUnauthorizedError,
  IsaValidationError,
} from "./apiError.js";

/** Response header carrying the server-assigned request correlation id. */
const REQUEST_ID_HEADER = "x-request-id";
/** Response header carrying the server's back-off hint. */
const RETRY_AFTER_HEADER = "retry-after";

/** Wire metadata the funnel threads onto every error it builds. */
interface WireMeta {
  /** HTTP status of the originating response. */
  status: number;
  requestId?: string;
  retryAfterSeconds?: number;
}

/**
 * Parse a raw HTTP response (status + body + headers) into a typed
 * `IsaApiError`.
 *
 * Resolution order:
 * 1. Body is a ProblemDetails JSON → map by `code` (the raw code is kept even
 *    for 429 and for codes the SDK does not know yet).
 * 2. status 429 without a ProblemDetails body → `IsaRateLimitError`.
 * 3. Body is a legacy ERR_* string → `IsaLicenseError`.
 * 4. Fallback → `IsaApiError` with code `unknown`.
 *
 * Every error carries the actual HTTP status, the `X-Request-Id` header (or
 * the body's `request_id`), the problem `doc_url`, and — for rate limits —
 * `Retry-After` in seconds. Header names are matched case-insensitively.
 *
 * The caller always gets a typed value; `null` or `undefined` is never
 * returned even for malformed responses. This is the absorption boundary.
 */
export function fromHttpResponse(
  status: number,
  body: string,
  headers: Readonly<Record<string, string>> = {},
): IsaApiError {
  const trimmed = body.trim();
  const asProblem = tryParseProblemDetails(trimmed);
  const meta = wireMeta(status, headers, asProblem);
  if (asProblem) return fromProblemDetails(asProblem, meta);
  if (status === 429) {
    return new IsaRateLimitError({
      message: trimmed || "rate limited",
      ...withRequestId(meta),
      ...(meta.retryAfterSeconds !== undefined && { retryAfterSeconds: meta.retryAfterSeconds }),
    });
  }
  const asLegacy = tryParseLegacyErr(status, trimmed, meta);
  if (asLegacy) return asLegacy;
  return new IsaApiError({
    message: trimmed || `HTTP ${status}`,
    code: "unknown",
    status,
    ...withRequestId(meta),
  });
}

/**
 * Map a parsed ProblemDetails into the right `IsaApiError` subclass. When
 * called directly (no originating response), the problem's own `status` is
 * used and no header metadata is attached.
 */
export function fromProblemDetails(
  problem: ProblemDetails,
  meta: WireMeta = wireMeta(problem.status, {}, problem),
): IsaApiError {
  const message = problem.detail ?? problem.title;
  const common = {
    message,
    raw: problem,
    ...withRequestId(meta),
    ...(problem.doc_url !== undefined && { docUrl: problem.doc_url }),
  };
  if ((problem.code as string) === "idempotency_conflict") {
    const raw = problem as ProblemDetails & { key?: unknown; first_seen_at?: unknown };
    return new IsaIdempotencyConflictError({
      ...common,
      key: typeof raw.key === "string" ? raw.key : "",
      firstSeenAt: typeof raw.first_seen_at === "string" ? raw.first_seen_at : "",
    });
  }
  if (problem.code === "license_locked") {
    return new IsaLicenseError("locked", message, {
      status: meta.status,
      raw: problem,
      ...withRequestId(meta),
    });
  }
  if (problem.code === "unauthorized") {
    return new IsaUnauthorizedError({ ...common, code: problem.code, status: meta.status });
  }
  if (problem.code === "validation_error") {
    return new IsaValidationError({
      ...common,
      status: meta.status,
      ...(problem.param !== undefined && { param: problem.param }),
    });
  }
  if (problem.code === "rate_limit_exceeded" || problem.code === "rate_limited" || meta.status === 429) {
    return new IsaRateLimitError({
      ...common,
      code: problem.code,
      ...(meta.retryAfterSeconds !== undefined && { retryAfterSeconds: meta.retryAfterSeconds }),
    });
  }
  return new IsaApiError({
    ...common,
    code: problem.code,
    status: meta.status,
    ...(problem.param !== undefined && { param: problem.param }),
  });
}

function withRequestId(meta: WireMeta): { requestId?: string } {
  return meta.requestId !== undefined ? { requestId: meta.requestId } : {};
}

/** Case-insensitive header lookup. */
function headerValue(headers: Readonly<Record<string, string>>, name: string): string | undefined {
  for (const key of Object.keys(headers)) {
    if (key.toLowerCase() === name) return headers[key];
  }
  return undefined;
}

/**
 * Parse `Retry-After`: delta-seconds or an HTTP-date. Returns seconds >= 0,
 * or `undefined` when absent or unparseable.
 */
function parseRetryAfter(value: string | undefined, nowMs: number): number | undefined {
  if (value === undefined) return undefined;
  const trimmed = value.trim();
  if (/^\d+(\.\d+)?$/.test(trimmed)) return Number(trimmed);
  const dateMs = Date.parse(trimmed);
  if (Number.isNaN(dateMs)) return undefined;
  return Math.max(0, (dateMs - nowMs) / 1000);
}

function wireMeta(
  status: number,
  headers: Readonly<Record<string, string>>,
  problem: ProblemDetails | undefined,
): WireMeta {
  const bodyRequestId = (problem as { request_id?: unknown } | undefined)?.request_id;
  const requestId = headerValue(headers, REQUEST_ID_HEADER)
    ?? (typeof bodyRequestId === "string" ? bodyRequestId : undefined);
  const retryAfterSeconds = parseRetryAfter(headerValue(headers, RETRY_AFTER_HEADER), Date.now());
  return {
    status,
    ...(requestId !== undefined && { requestId }),
    ...(retryAfterSeconds !== undefined && { retryAfterSeconds }),
  };
}

const INVALID_CREDENTIALS_CODE: IsaLicenseErrorCode = "invalid_credentials";

const LEGACY_ERR_MAP: Readonly<Record<string, IsaLicenseErrorCode>> = {
  ERR_MAX_ACTIVATIONS: "max_activations",
  ERR_INACTIVE: "inactive",
  ERR_ACTIVE_ELSEWHERE: "active_elsewhere",
  ERR_LOCKED: "locked",
  ERR_INVALID_CREDENTIALS: INVALID_CREDENTIALS_CODE,
  NO_EMAIL: "no_email",
};

/** Best-effort ProblemDetails parse; returns `undefined` for non-JSON bodies. */
function tryParseProblemDetails(body: string): ProblemDetails | undefined {
  if (!body.startsWith("{")) return undefined;
  try {
    const parsed: unknown = JSON.parse(body);
    return isProblemDetails(parsed) ? parsed : undefined;
  } catch {
    return undefined;
  }
}

/**
 * Map a known legacy token to an `IsaLicenseError`. Unknown `ERR_*` strings
 * collapse to `unknown` so consumers never have to mirror the exhaustive
 * token list themselves.
 */
function tryParseLegacyErr(status: number, body: string, meta: WireMeta): IsaLicenseError | undefined {
  const opts = { status, ...withRequestId(meta) };
  const mapped = LEGACY_ERR_MAP[body];
  if (mapped) return new IsaLicenseError(mapped, body, opts);
  if (body.startsWith("ERR_")) return new IsaLicenseError("unknown", body, opts);
  return undefined;
}
