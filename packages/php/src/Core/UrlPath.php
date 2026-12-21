<?php

declare(strict_types=1);

namespace Isa\Sdk\Core;

use InvalidArgumentException;

/**
 * Turns caller-supplied identifiers into request path segments. Every SDK
 * call that names a resource by id in its URL path goes through
 * {@see UrlPath::segment()}, so an id can only ever address that resource.
 *
 * @internal
 */
final class UrlPath
{
    private const DOT_SEGMENTS = ['.', '..'];

    /**
     * Whether `$value` can be sent as exactly one URL path segment.
     *
     * Escaping alone is not enough: `rawurlencode` leaves `.` and `..`
     * intact, and curl and HTTP servers collapse those dot segments into a
     * different path. A value containing `/` names more than one segment
     * even once escaped, because some servers decode `%2F` before routing.
     * Neither, nor the empty string, is a segment.
     */
    public static function isSegment(string $value): bool
    {
        return $value !== ''
            && ! in_array($value, self::DOT_SEGMENTS, true)
            && ! str_contains($value, '/');
    }

    /**
     * Return `$value` escaped as exactly one URL path segment.
     *
     * @throws InvalidArgumentException when `$value` fails {@see isSegment()}.
     */
    public static function segment(string $value): string
    {
        if (! self::isSegment($value)) {
            throw new InvalidArgumentException(
                json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                . ' is not a single URL path segment',
            );
        }
        return rawurlencode($value);
    }
}
