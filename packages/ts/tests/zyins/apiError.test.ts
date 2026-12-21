/**
 * Phase 1 — IsaIdempotencyConflictError surfaces from 409 ProblemDetails
 * with `idempotency_conflict` code (SDK_DESIGN §10.3).
 */
import { describe, expect, it } from "vitest";
import {
  fromHttpResponse,
  fromProblemDetails,
  IsaApiError,
  IsaIdempotencyConflictError,
  IsaRateLimitError,
  IsaUnauthorizedError,
  IsaValidationError,
} from "../../src/zyins";

const CONFLICT_BODY = JSON.stringify({
  type: "https://docs.isaapi.com/errors/idempotency_conflict",
  title: "Idempotency conflict",
  status: 409,
  code: "idempotency_conflict",
  detail: "key was first used with a different body",
  key: "550e8400-e29b-41d4-a716-446655440000",
  first_seen_at: "2026-05-18T12:34:56Z",
  request_id: "req_01HZ",
  doc_url: "https://docs.isaapi.com/errors/idempotency_conflict",
});

describe("IsaIdempotencyConflictError", () => {
  it("is an IsaApiError with status 409 and code idempotency_conflict", () => {
    const err = new IsaIdempotencyConflictError({
      message: "conflict",
      key: "k",
      firstSeenAt: "t",
    });
    expect(err).toBeInstanceOf(IsaApiError);
    expect(err.status).toBe(409);
    expect(err.code).toBe("idempotency_conflict");
    expect(err.key).toBe("k");
    expect(err.firstSeenAt).toBe("t");
  });

  it("is thrown by fromHttpResponse on 409 + idempotency_conflict body", () => {
    const err = fromHttpResponse(409, CONFLICT_BODY);
    expect(err).toBeInstanceOf(IsaIdempotencyConflictError);
    const conflict = err as IsaIdempotencyConflictError;
    expect(conflict.key).toBe("550e8400-e29b-41d4-a716-446655440000");
    expect(conflict.firstSeenAt).toBe("2026-05-18T12:34:56Z");
    expect(conflict.requestId).toBe("req_01HZ");
    expect(conflict.docUrl).toBe("https://docs.isaapi.com/errors/idempotency_conflict");
  });

  it("is thrown by fromProblemDetails directly", () => {
    const parsed = JSON.parse(CONFLICT_BODY);
    const err = fromProblemDetails(parsed);
    expect(err).toBeInstanceOf(IsaIdempotencyConflictError);
  });
});

describe("IsaRateLimitError", () => {
  it("uses the server rate_limit_exceeded code for raw 429 responses", () => {
    const err = fromHttpResponse(429, "slow down");
    expect(err).toBeInstanceOf(IsaRateLimitError);
    expect(err.code).toBe("rate_limit_exceeded");
  });

  it("maps rate_limit_exceeded ProblemDetails to IsaRateLimitError", () => {
    const err = fromProblemDetails({
      type: "https://docs.isaapi.com/errors/rate_limit_exceeded",
      title: "Too Many Requests",
      status: 429,
      code: "rate_limit_exceeded",
      detail: "slow down",
    });
    expect(err).toBeInstanceOf(IsaRateLimitError);
    expect(err.code).toBe("rate_limit_exceeded");
  });

  it("keeps legacy rate_limited ProblemDetails as rate limited", () => {
    const err = fromProblemDetails({
      type: "https://docs.isaapi.com/errors/rate_limited",
      title: "Too Many Requests",
      status: 429,
      code: "rate_limited",
      detail: "slow down",
    });
    expect(err).toBeInstanceOf(IsaRateLimitError);
    expect(err.code).toBe("rate_limited");
  });

  it("preserves Retry-After seconds, X-Request-Id, doc_url and the raw code on a 429 ProblemDetails", () => {
    const err = fromHttpResponse(
      429,
      JSON.stringify({
        type: "https://docs.isaapi.com/errors/rate_limited",
        title: "Too Many Requests",
        status: 429,
        code: "rate_limited",
        detail: "daily quota used",
        doc_url: "https://docs.isaapi.com/errors/rate_limited",
      }),
      { "retry-after": "17", "x-request-id": "req_429" },
    );
    expect(err).toBeInstanceOf(IsaRateLimitError);
    const limited = err as IsaRateLimitError;
    expect(limited.status).toBe(429);
    expect(limited.code).toBe("rate_limited");
    expect(limited.retryAfterSeconds).toBe(17);
    expect(limited.requestId).toBe("req_429");
    expect(limited.docUrl).toBe("https://docs.isaapi.com/errors/rate_limited");
  });

  it("reads Retry-After and X-Request-Id case-insensitively on a plain-text 429", () => {
    const err = fromHttpResponse(429, "slow down", { "Retry-After": "3", "X-Request-Id": "req_txt" });
    expect(err).toBeInstanceOf(IsaRateLimitError);
    expect((err as IsaRateLimitError).retryAfterSeconds).toBe(3);
    expect(err.requestId).toBe("req_txt");
  });

  it("converts an HTTP-date Retry-After into non-negative seconds and ignores garbage", () => {
    const future = new Date(Date.now() + 60_000).toUTCString();
    const dated = fromHttpResponse(429, "slow", { "retry-after": future }) as IsaRateLimitError;
    expect(dated.retryAfterSeconds).toBeGreaterThan(50);
    expect(dated.retryAfterSeconds).toBeLessThanOrEqual(60);
    const past = fromHttpResponse(429, "slow", {
      "retry-after": "Wed, 21 Oct 2015 07:28:00 GMT",
    }) as IsaRateLimitError;
    expect(past.retryAfterSeconds).toBe(0);
    const junk = fromHttpResponse(429, "slow", { "retry-after": "soon" }) as IsaRateLimitError;
    expect(junk.retryAfterSeconds).toBeUndefined();
  });
});

describe("wire metadata on non-429 errors", () => {
  it("keeps the actual status and X-Request-Id on unauthorized and validation errors", () => {
    const forbidden = fromHttpResponse(
      403,
      JSON.stringify({
        type: "https://docs.isaapi.com/errors/unauthorized",
        title: "Forbidden",
        status: 403,
        code: "unauthorized",
        detail: "scope missing",
        doc_url: "https://docs.isaapi.com/errors/unauthorized",
      }),
      { "x-request-id": "req_403" },
    );
    expect(forbidden).toBeInstanceOf(IsaUnauthorizedError);
    expect(forbidden.status).toBe(403);
    expect(forbidden.requestId).toBe("req_403");
    expect(forbidden.docUrl).toBe("https://docs.isaapi.com/errors/unauthorized");

    const invalid = fromHttpResponse(
      422,
      JSON.stringify({
        type: "https://docs.isaapi.com/errors/validation_error",
        title: "Unprocessable",
        status: 422,
        code: "validation_error",
        detail: "bad field",
        param: "applicant.age",
      }),
      { "x-request-id": "req_422" },
    );
    expect(invalid).toBeInstanceOf(IsaValidationError);
    expect(invalid.status).toBe(422);
    expect(invalid.param).toBe("applicant.age");
    expect(invalid.requestId).toBe("req_422");
  });

  it("attaches the request id to unknown-code and non-problem failures", () => {
    const unknown = fromHttpResponse(502, "bad gateway", { "x-request-id": "req_502" });
    expect(unknown.code).toBe("unknown");
    expect(unknown.status).toBe(502);
    expect(unknown.requestId).toBe("req_502");
  });
});
