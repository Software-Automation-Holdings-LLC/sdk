// Turns caller-supplied identifiers into request path segments. Every SDK
// call that names a resource by id in its URL path goes through
// UrlPath.Segment, so an id can only ever address that resource.
namespace Isa.Sdk.Core;

internal static class UrlPath
{
  /// <summary>
  /// Return <paramref name="value"/> escaped as exactly one URL path segment.
  /// </summary>
  /// <remarks>
  /// Escaping alone is not enough: <see cref="Uri.EscapeDataString(string)"/>
  /// leaves <c>.</c> and <c>..</c> intact, and <see cref="Uri"/> and HTTP
  /// servers collapse those dot segments into a different path. A value
  /// containing <c>/</c> names more than one segment even once escaped,
  /// because some servers decode <c>%2F</c> before routing.
  /// </remarks>
  /// <exception cref="ArgumentException">
  /// <paramref name="value"/> is null, empty, a dot segment, or contains <c>/</c>.
  /// </exception>
  internal static string Segment(string? value, string paramName)
  {
    if (value is null || value.Length == 0 || value == "." || value == ".." || value.IndexOf('/') >= 0)
      throw new ArgumentException($"\"{value}\" is not a single URL path segment", paramName);
    return Uri.EscapeDataString(value);
  }
}
