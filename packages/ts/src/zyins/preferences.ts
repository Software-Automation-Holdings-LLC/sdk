/**
 * Tier 3 preferences operations — `GET /v2/preferences/restore` + `POST /v2/preferences/backup`.
 *
 * Preferences are an opaque JSON document stored per (email,
 * license_order). The SDK does not interpret the document; callers
 * serialize their own settings shape and pass through. Identity is derived
 * from License-HMAC auth headers — body carries no credentials.
 *
 * See `docs/design/cases-email-branding-surface.md` for the #149 auth
 * elevation. When session credentials replace License-HMAC the SDK surface
 * stays unchanged.
 */

import { buildLicenseHMACHeaders } from "../core/index.js";
import { type Clock, systemClock } from "../core/index.js";
import { type AuthContext } from "./auth.js";
import { fromHttpResponse } from "./errors.js";
import { deriveIdempotencyKey } from "./idempotency.js";
import { isRecord, parseJsonResponse, unwrapEnvelope } from "./response.js";
import { type Transport } from "./transport.js";

const PREFERENCES_RESTORE_PATH = "/v2/preferences/restore";
const PREFERENCES_BACKUP_PATH = "/v2/preferences/backup";

/** Opaque preferences document. */
export type PreferencesDocument = Record<string, unknown>;

export interface PreferencesLookupResult {
  prefs: PreferencesDocument;
}

export interface PreferencesSetRequest {
  prefs: PreferencesDocument;
}

export interface PreferencesSetResult {
  prefs: PreferencesDocument;
}

export interface PreferencesContext {
  baseUrl: string;
  auth: AuthContext;
  transport: Transport;
  clock: Clock;
  idempotencyKey?: string;
}

/** Fetch the caller's preferences document. */
export async function lookup(ctx: PreferencesContext): Promise<PreferencesLookupResult> {
  const headers = await buildLicenseHMACHeaders(
    ctx.auth.licenseKey,
    ctx.auth.orderId,
    ctx.auth.email,
    "GET",
    PREFERENCES_RESTORE_PATH,
    "",
    ctx.auth.deviceId,
    ctx.clock ?? systemClock,
  );
  const response = await ctx.transport({
    url: `${ctx.baseUrl}${PREFERENCES_RESTORE_PATH}`,
    method: "GET",
    headers: { ...headers, Accept: "application/json" },
    body: "",
  });
  if (response.status >= 200 && response.status < 300) {
    return { prefs: parsePrefsBody(response.body) };
  }
  throw fromHttpResponse(response.status, response.body, response.headers);
}

/** Upsert the caller's preferences document. */
export async function set(
  request: PreferencesSetRequest,
  ctx: PreferencesContext,
): Promise<PreferencesSetResult> {
  if (!request || !isRecord(request.prefs)) {
    throw new Error("zyins: preferences.set requires a prefs object");
  }
  const body = JSON.stringify({ prefs: request.prefs });
  const idempotencyKey = ctx.idempotencyKey
    ?? (await deriveIdempotencyKey({ deviceId: ctx.auth.deviceId, op: "preferences_set", body }));
  const headers = await buildLicenseHMACHeaders(
    ctx.auth.licenseKey,
    ctx.auth.orderId,
    ctx.auth.email,
    "POST",
    PREFERENCES_BACKUP_PATH,
    body,
    ctx.auth.deviceId,
    ctx.clock ?? systemClock,
  );
  const response = await ctx.transport({
    url: `${ctx.baseUrl}${PREFERENCES_BACKUP_PATH}`,
    method: "POST",
    headers: {
      ...headers,
      "Content-Type": "application/json",
      Accept: "application/json",
      "Idempotency-Key": idempotencyKey,
    },
    body,
  });
  if (response.status >= 200 && response.status < 300) {
    return { prefs: parsePrefsBody(response.body, request.prefs) };
  }
  throw fromHttpResponse(response.status, response.body, response.headers);
}

/**
 * Parse a `{prefs: {...}}` or enveloped response. Falls back to the
 * supplied request prefs when the server returns an empty body on success
 * (POST may return 204-style empty on no-extra-data).
 */
function parsePrefsBody(body: string, fallback?: PreferencesDocument): PreferencesDocument {
  if (!body) return fallback ?? {};
  const parsed = parseJsonResponse(body, "preferences");
  const root = unwrapEnvelope(parsed);
  if (isRecord(root) && "prefs" in root) {
    const prefs = root.prefs;
    if (isRecord(prefs)) {
      return prefs;
    }
  }
  if (isRecord(root)) {
    return root;
  }
  return fallback ?? {};
}
