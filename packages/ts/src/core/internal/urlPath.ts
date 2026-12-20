/**
 * Turns caller-supplied identifiers into request path segments. Every SDK
 * call that names a resource by id in its URL path goes through
 * {@link pathSegment}, so an id can only ever address that resource.
 */

const DOT_SEGMENTS: ReadonlySet<string> = new Set([".", ".."]);

/**
 * Whether `value` can be sent as exactly one URL path segment.
 *
 * Escaping alone is not enough: `encodeURIComponent` leaves `.` and `..`
 * intact, and the WHATWG URL parser behind `fetch` collapses those dot
 * segments into a different path. A value containing `/` names more than
 * one segment even once escaped, because some servers decode `%2F` before
 * routing. Neither, nor the empty string, is a segment.
 */
export function isPathSegment(value: string): boolean {
  return value.length > 0 && !DOT_SEGMENTS.has(value) && !value.includes("/");
}

/**
 * Return `value` escaped as exactly one URL path segment.
 *
 * @throws Error when `value` fails {@link isPathSegment}.
 */
export function pathSegment(value: string): string {
  if (!isPathSegment(value)) {
    throw new Error(`${JSON.stringify(value)} is not a single URL path segment`);
  }
  return encodeURIComponent(value);
}
