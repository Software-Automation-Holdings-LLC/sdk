"""Phrase-join bounds for the condition autocorrector.

A few thousand short words are only a few kilobytes, but ``correct`` joins
every contiguous span before the typo-map lookup. These tests fail while
that work is unbounded: each attack case is killed if it is still running
after ``DEADLINE_SECONDS``. They pass when the same call returns the
normalized text, or refuses, within the deadline — including when a real
typo sits at the front of the paste.

Short typos must still correct. Run from ``packages/python``:

    python3 -m pytest tests/zyins/test_autocorrect_phrase_join_bounds.py
"""

from __future__ import annotations

import multiprocessing
from collections.abc import Callable
from multiprocessing.queues import Queue
from typing import Any

import pytest

from sah_sdk import Isa
from sah_sdk.core.transport import TransportResponse
from sah_sdk.zyins.datasets_v3 import DatasetBundleV3, parse_datasets_v3_envelope
from sah_sdk.zyins.reference.autocorrector import (
    AutocorrectAppliedEvent,
    AutocorrectMode,
    DefaultAutocorrector,
)

ATTACK_WORD_COUNT = 4_000
DEADLINE_SECONDS = 2.0
_WORD = "zz"
_TYPO_MAP = {"HYPRTENSION": "HYPERTENSION"}
_PROBE = "hyprtension"
_PROBE_CORRECTED = "HYPERTENSION"

_BUNDLE_JSON = """{
  "object": "datasets_catalog",
  "data": {
    "catalog_version": "fixture-3.0",
    "datasets": {
      "conditions": {"version": "c", "item_count": 0, "items": []},
      "medications": {"version": "m", "item_count": 0, "items": []},
      "spelling_corrections": {
        "version": "s",
        "item_count": 1,
        "items": [
          {"id": "spl_001", "from": "HYPRTENSION", "to": "HYPERTENSION"}
        ]
      }
    }
  }
}"""

_ENTRIES = ("reference", "kernel", "zyins")
_MODES = ("submit", "keyup")


class _ExplodingTransport:
    """Raises on any request so a bound check cannot hide behind a network call."""

    def request(self, *_args: object, **_kwargs: object) -> TransportResponse:
        raise AssertionError("network was contacted")


def _bundle() -> DatasetBundleV3:
    return parse_datasets_v3_envelope(_BUNDLE_JSON, etag=None)


def _attack_text(separator: str = " ") -> str:
    return separator.join([_WORD] * ATTACK_WORD_COUNT)


def _normalized() -> str:
    return " ".join([_WORD.upper()] * ATTACK_WORD_COUNT)


def _isa() -> Isa:
    return Isa.with_bearer(datasets=_bundle(), transport=_ExplodingTransport())


def _build(entry: str, on_applied: Callable[[AutocorrectAppliedEvent], None] | None) -> Any:
    if entry == "reference":
        return DefaultAutocorrector(typo_map=_TYPO_MAP, on_applied=on_applied).clone()
    if entry == "kernel":
        return _isa().autocorrector.create(typo_map=_TYPO_MAP, on_applied=on_applied)
    if entry == "zyins":
        return _isa().zyins.autocorrector
    raise AssertionError(f"unknown entry {entry}")


def _worker(
    queue: Queue[tuple[str, str, int]],
    entry: str,
    mode: AutocorrectMode,
    text: str,
) -> None:
    events: list[str] = []

    def _record(event: AutocorrectAppliedEvent) -> None:
        events.append(event.window)

    try:
        corrector = _build(entry, _record)
        probe = corrector.correct(_PROBE, mode="submit")
    except Exception as exc:
        queue.put(("setup", f"{type(exc).__name__}: {exc}", 0))
        return
    if probe != _PROBE_CORRECTED:
        queue.put(("setup", f"spelling map did not correct the probe: {probe!r}", 0))
        return
    try:
        result = corrector.correct(text, mode=mode)
    except Exception as exc:
        queue.put(("raised", type(exc).__name__, len(events)))
        return
    queue.put(("returned", result, len(events)))


def _run(entry: str, mode: AutocorrectMode, text: str) -> tuple[str, str, int]:
    context = multiprocessing.get_context("fork")
    queue: Queue[tuple[str, str, int]] = context.Queue()
    process = context.Process(target=_worker, args=(queue, entry, mode, text))
    process.start()
    process.join(DEADLINE_SECONDS)
    if process.is_alive():
        process.terminate()
        process.join(5)
        if process.is_alive():
            process.kill()
            process.join(5)
        pytest.fail(
            f"{entry} correct(mode={mode}) still running after {DEADLINE_SECONDS}s "
            f"on {ATTACK_WORD_COUNT} words ({len(text)} bytes)"
        )
    if process.exitcode != 0:
        pytest.fail(f"{entry} correct(mode={mode}) worker exited {process.exitcode}")
    status, payload, events = queue.get(timeout=5)
    if status == "setup":
        pytest.fail(payload)
    if status == "raised" and events != 0:
        pytest.fail(f"{entry} reported {events} corrections before refusing")
    return status, payload, events


def _assert_plain(entry: str, mode: AutocorrectMode, text: str) -> None:
    status, payload, events = _run(entry, mode, text)
    if status == "returned":
        assert payload == _normalized()
        assert events == 0
        return
    if status != "raised":
        pytest.fail(status)


@pytest.mark.parametrize("entry", _ENTRIES)
@pytest.mark.parametrize("mode", _MODES)
def test_thousands_of_short_words_stay_within_deadline(entry: str, mode: AutocorrectMode) -> None:
    _assert_plain(entry, mode, _attack_text(" "))


def test_newline_separated_words_on_zyins_autocorrector_stay_within_deadline() -> None:
    _assert_plain("zyins", "submit", _attack_text("\n"))


def test_tab_separated_words_on_reference_autocorrector_stay_within_deadline() -> None:
    _assert_plain("reference", "keyup", _attack_text("\t"))


def test_leading_typo_does_not_unlock_an_unbounded_tail() -> None:
    text = f"{_PROBE} {_attack_text(' ')}"
    status, payload, events = _run("reference", "submit", text)
    if status == "raised":
        assert events == 0
        return
    rest = _normalized()
    corrected = f"{_PROBE_CORRECTED} {rest}"
    untouched = f"{_PROBE.upper()} {rest}"
    assert payload in {corrected, untouched}
    if payload == untouched:
        assert events == 0


@pytest.mark.parametrize("entry", _ENTRIES)
def test_short_condition_typo_still_corrects(entry: str) -> None:
    corrector = _build(entry, None)
    assert corrector.correct(_PROBE, mode="submit") == _PROBE_CORRECTED
