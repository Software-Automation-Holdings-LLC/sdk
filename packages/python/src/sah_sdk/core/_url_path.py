"""Turn caller-supplied identifiers into request path segments.

Every SDK call that names a resource by id in its URL path goes through
:func:`path_segment`, so an id can only ever address that resource.
"""

from __future__ import annotations

from urllib.parse import quote

_DOT_SEGMENTS = frozenset({".", ".."})


def path_segment(value: str) -> str:
    """Return ``value`` escaped as exactly one URL path segment.

    Escaping alone is not enough: ``quote`` leaves ``.`` and ``..`` intact,
    and HTTP clients and servers collapse those dot segments into a
    different path. A value containing ``/`` names more than one segment
    even once escaped, because some servers decode ``%2F`` before routing.
    Raises ``ValueError`` for all three, and for the empty value, rather
    than send them.
    """
    if not value or value in _DOT_SEGMENTS or "/" in value:
        raise ValueError(f"{value!r} is not a single URL path segment")
    return quote(value, safe="")
