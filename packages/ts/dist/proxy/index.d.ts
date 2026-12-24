/**
 * @isa-sdk/proxy — internal transport package.
 *
 * The session-authenticated proxy-call wiring that product facades
 * (@isa-sdk/zyins, @isa-sdk/rapidsign) compose with.
 * Application code should NOT import from this package directly; it
 * imports the product facade, which has @isa-sdk/proxy as a transitive
 * dependency (ADR-035 "Proxy is internal-facing").
 */
export { assertSessionIdentityForProxyCall, proxyCall as proxyCallV2, type ProxyCallBinding, type ProxyCallOptions, type ProxyCallResult, } from "./call.js";
//# sourceMappingURL=index.d.ts.map