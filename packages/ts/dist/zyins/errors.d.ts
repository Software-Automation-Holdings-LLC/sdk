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
import { type ProblemDetails } from "../core/index.js";
import { IsaApiError } from "./apiError.js";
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
export declare function fromHttpResponse(status: number, body: string, headers?: Readonly<Record<string, string>>): IsaApiError;
/**
 * Map a parsed ProblemDetails into the right `IsaApiError` subclass. When
 * called directly (no originating response), the problem's own `status` is
 * used and no header metadata is attached.
 */
export declare function fromProblemDetails(problem: ProblemDetails, meta?: WireMeta): IsaApiError;
export {};
//# sourceMappingURL=errors.d.ts.map