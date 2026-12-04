"""Spec for the cubic n-gram join in autocorrect.

These tests fail until word count, input length, and n-gram width are
capped before every span is joined. Past a cap, normalized text or a
validation error is acceptable. A multi-word catalog key must still
correct.
"""

from __future__ import annotations

import time
from collections.abc import Callable

from sah_sdk import Isa
from sah_sdk.core.transport import TransportResponse
from sah_sdk.zyins.datasets_v3 import parse_datasets_v3_envelope
from sah_sdk.zyins.reference.autocorrector import DefaultAutocorrector, create

ATTACK_WORD_COUNT = 1600
MAX_ATTACK_MS = 400
PHRASE_TYPO = "HIGH BLOOD PRESURE"
PHRASE_FIX = "HIGH BLOOD PRESSURE"
WORD_TYPO = "HYPRTENSION"
WORD_FIX = "HYPERTENSION"

_BUNDLE_JSON = """{
  "object": "datasets_catalog",
  "data": {
    "catalog_version": "bounds",
    "datasets": {
      "spelling_corrections": {
        "version": "s1",
        "item_count": 1,
        "items": [
          {"id": "spl", "name": "HIGH BLOOD PRESURE", "from": "HIGH BLOOD PRESURE", "to": "HIGH BLOOD PRESSURE"}
        ]
      }
    }
  }
}"""


class _ExplodingTransport:
    def request(self, *_args: object, **_kwargs: object) -> TransportResponse:
        raise AssertionError("network was contacted")


def _attack_text() -> str:
    return " ".join(["aa"] * ATTACK_WORD_COUNT)


def _elapsed_ms(run: Callable[[], object]) -> float:
    started = time.perf_counter()
    try:
        run()
    except Exception:
        return (time.perf_counter() - started) * 1000
    return (time.perf_counter() - started) * 1000


def _expect_bounded(run: Callable[[], object]) -> None:
    elapsed = _elapsed_ms(run)
    assert elapsed < MAX_ATTACK_MS, f"correct() spent {elapsed:.0f}ms on {ATTACK_WORD_COUNT} words"


def test_zyins_autocorrector_stays_bounded_after_the_spelling_table_loads() -> None:
    bundle = parse_datasets_v3_envelope(_BUNDLE_JSON, etag=None)
    isa = Isa.with_bearer(datasets=bundle, transport=_ExplodingTransport())

    assert isa.zyins.autocorrector.correct("high blood presure", mode="submit") == PHRASE_FIX
    _expect_bounded(lambda: isa.zyins.autocorrector.correct(_attack_text(), mode="submit"))


def test_kernel_create_stays_bounded_in_keyup_mode() -> None:
    corrector = create(typo_map={WORD_TYPO: WORD_FIX})

    assert corrector.correct("hyprtension", mode="keyup") == WORD_FIX
    assert corrector.clone().correct("hyprtension", mode="submit") == WORD_FIX
    _expect_bounded(lambda: corrector.correct(_attack_text(), mode="keyup"))


def test_default_autocorrector_stays_bounded_for_a_one_word_key() -> None:
    corrector = DefaultAutocorrector(typo_map={WORD_TYPO: WORD_FIX})
    assert corrector.correct("hyprtension", mode="submit") == WORD_FIX
    _expect_bounded(lambda: corrector.correct(_attack_text(), mode="submit"))
