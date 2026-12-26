"""DefaultAutocorrector joins every whitespace window before the map lookup.

At most 64 tokens are scanned. One more token comes back unchanged, and a
long run must not spend its time in those joins.
"""

from __future__ import annotations

import time

from sah_sdk.zyins.reference.autocorrector import (
    AutocorrectAppliedEvent,
    DefaultAutocorrector,
    create,
)

MAX_WORDS = 64
ATTACK_WORDS = 1500
BOUND_SECONDS = 0.75


def _words(token: str, count: int) -> str:
    return " ".join([token] * count)


def test_at_word_limit_still_applies_the_typo() -> None:
    ac = DefaultAutocorrector(typo_map={"HYPRTENSION": "HYPERTENSION"})
    text = _words("hyprtension", 1) + " " + _words("ok", MAX_WORDS - 1)
    expected = _words("HYPERTENSION", 1) + " " + _words("OK", MAX_WORDS - 1)

    assert ac.correct(text, mode="submit") == expected
    assert ac.clone().correct(text, mode="submit") == expected


def test_one_past_word_limit_returns_the_original_text() -> None:
    ac = create(typo_map={"ZZ": "FIXED"})
    text = _words("zz", MAX_WORDS + 1)

    assert ac.correct(text, mode="submit") == text
    assert ac.correct(text, mode="keyup") == text


def test_one_past_word_limit_does_not_emit_applied() -> None:
    applied: list[AutocorrectAppliedEvent] = []
    ac = DefaultAutocorrector(typo_map={"ZZ": "FIXED"}, on_applied=applied.append)
    text = _words("zz", MAX_WORDS + 1) + " "

    assert ac.correct(text, mode="submit") == text
    assert applied == []


def test_unmatched_map_attack_sized_input_returns_original_within_bound() -> None:
    ac = DefaultAutocorrector(typo_map={"NOMATCH": "NONE"})
    text = "\t".join(["zz"] * ATTACK_WORDS)
    ac.correct("ok", mode="submit")

    started = time.perf_counter()
    got = ac.correct(text, mode="submit")
    elapsed = time.perf_counter() - started

    if got != text or elapsed >= BOUND_SECONDS:
        raise AssertionError(
            f"attack text rewritten={got != text} elapsed_ms={elapsed * 1000:.0f}"
        )
