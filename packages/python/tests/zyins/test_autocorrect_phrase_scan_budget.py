"""Spelling correction must stay bounded for caller-supplied text.

``DefaultAutocorrector.correct`` walks every contiguous phrase when the
typo map is non-empty. Unmatched tokens never short-circuit that walk.
These tests fail while the walk is unbounded and pass once correction
refuses over-long input or only tests windows up to the longest key.

The module is loaded from its source file. ``sah_sdk``'s package
initializer imports the rest of the SDK, which this budget does not use.
"""

from __future__ import annotations

import importlib.util
import sys
import time
import unittest
from pathlib import Path
from types import ModuleType

WORD_COUNT = 1500
BUDGET_SECONDS = 0.25
UNMATCHED_TOKEN = "ZZQX"
TYPO_MAP = {
    "HBP": "HIGH BLOOD PRESSURE",
    "HIGH BLOOD PRESSURE": "HYPERTENSION",
}


def _load_autocorrector() -> ModuleType:
    source = (
        Path(__file__).resolve().parents[2]
        / "src"
        / "sah_sdk"
        / "zyins"
        / "reference"
        / "autocorrector.py"
    )
    spec = importlib.util.spec_from_file_location(
        "sah_sdk.zyins.reference.autocorrector",
        source,
    )
    if spec is None or spec.loader is None:
        raise RuntimeError(f"could not load autocorrector source at {source}")
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


class PhraseScanBudgetTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.module = _load_autocorrector()

    def test_default_autocorrector_unmatched_submit_returns_within_budget(self) -> None:
        self._assert_unmatched_within_budget("submit")

    def test_default_autocorrector_unmatched_keyup_returns_within_budget(self) -> None:
        self._assert_unmatched_within_budget("keyup")

    def test_factory_unmatched_submit_returns_within_budget(self) -> None:
        text = _unmatched_text()
        corrector = self.module.create(typo_map=TYPO_MAP)
        started = time.perf_counter()
        actual = corrector.correct(text, mode="submit")
        elapsed = time.perf_counter() - started
        self.assertLess(elapsed, BUDGET_SECONDS, f"create().correct took {elapsed:.3f}s")
        self.assertEqual(actual, text)

    def test_ordinary_phrase_still_applies_longest_key(self) -> None:
        corrector = self.module.DefaultAutocorrector(typo_map=TYPO_MAP)
        self.assertEqual(
            corrector.correct("patient has high blood pressure today", mode="submit"),
            "PATIENT HAS HYPERTENSION TODAY",
        )
        self.assertEqual(
            corrector.correct("notes mention hbp", mode="submit"),
            "NOTES MENTION HIGH BLOOD PRESSURE",
        )

    def _assert_unmatched_within_budget(self, mode: str) -> None:
        text = _unmatched_text()
        corrector = self.module.DefaultAutocorrector(typo_map=TYPO_MAP)
        started = time.perf_counter()
        actual = corrector.correct(text, mode=mode)
        elapsed = time.perf_counter() - started
        self.assertLess(
            elapsed,
            BUDGET_SECONDS,
            f"correct({mode}) took {elapsed:.3f}s for {WORD_COUNT} unmatched tokens; "
            "the phrase walk is still unbounded",
        )
        self.assertEqual(actual, text)


def _unmatched_text() -> str:
    return " ".join([UNMATCHED_TOKEN] * WORD_COUNT)


if __name__ == "__main__":
    unittest.main()
