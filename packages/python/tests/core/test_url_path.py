"""``path_segment`` confines a caller-supplied id to one URL path segment."""

from __future__ import annotations

import pytest

from sah_sdk.core._url_path import path_segment


@pytest.mark.parametrize(
    ("value", "expected"),
    [
        ("case_abc", "case_abc"),
        ("Mutual of Omaha", "Mutual%20of%20Omaha"),
        ("case?x=1", "case%3Fx%3D1"),
        ("case#frag", "case%23frag"),
        ("%2e%2e", "%252e%252e"),
        ("...", "..."),
    ],
)
def test_path_segment_single_segment_returns_escaped_value(
    value: str, expected: str
) -> None:
    assert path_segment(value) == expected


@pytest.mark.parametrize(
    "value", ["", ".", "..", "a/b", "/", "/v1/licenses", "../licenses", "%2e%2e/v1"]
)
def test_path_segment_value_that_is_not_one_segment_raises(value: str) -> None:
    with pytest.raises(ValueError, match="not a single URL path segment"):
        path_segment(value)
