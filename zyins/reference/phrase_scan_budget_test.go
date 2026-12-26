package reference_test

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/Software-Automation-Holdings-LLC/sdk/zyins/reference"
)

// Spelling correction must stay bounded for caller-supplied text.
//
// Correct walks every contiguous phrase when the typo map is non-empty.
// Unmatched tokens never short-circuit that walk, so a few thousand
// tokens hold the caller. These tests fail while the walk is unbounded
// and pass once correction refuses over-long input or only tests
// windows up to the longest typo-map key.

const (
	unmatchedToken = "ZZQX"
	wordCount      = 1500
	budget         = 250 * time.Millisecond
)

func TestDefaultAutocorrector_UnmatchedSubmit_ReturnsWithinBudget(t *testing.T) {
	assertUnmatchedWithinBudget(t, reference.AutocorrectModeSubmit)
}

func TestDefaultAutocorrector_UnmatchedKeyup_ReturnsWithinBudget(t *testing.T) {
	assertUnmatchedWithinBudget(t, reference.AutocorrectModeKeyup)
}

func TestDefaultAutocorrector_OrdinaryPhrase_StillAppliesLongestKey(t *testing.T) {
	ac := newBudgetAutocorrector()
	got := ac.Correct(context.Background(), "patient has high blood pressure today", reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	})
	if got != "PATIENT HAS HYPERTENSION TODAY" {
		t.Fatalf("longest key was not applied: %q", got)
	}
	got = ac.Correct(context.Background(), "notes mention hbp", reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	})
	if got != "NOTES MENTION HIGH BLOOD PRESSURE" {
		t.Fatalf("single-token key was not applied: %q", got)
	}
}

func assertUnmatchedWithinBudget(t *testing.T, mode reference.AutocorrectMode) {
	t.Helper()
	text := unmatchedText()
	ac := newBudgetAutocorrector()
	started := time.Now()
	got := ac.Correct(context.Background(), text, reference.CorrectOptions{Mode: mode})
	elapsed := time.Since(started)
	if elapsed >= budget {
		t.Fatalf("Correct(%s) took %s for %d unmatched tokens; the phrase walk is still unbounded", mode, elapsed, wordCount)
	}
	if got != text {
		t.Fatalf("unmatched text was rewritten")
	}
}

func newBudgetAutocorrector() *reference.DefaultAutocorrector {
	return reference.NewDefaultAutocorrector(map[string]string{
		"HBP":                 "HIGH BLOOD PRESSURE",
		"HIGH BLOOD PRESSURE": "HYPERTENSION",
	})
}

func unmatchedText() string {
	return strings.TrimSpace(strings.Repeat(unmatchedToken+" ", wordCount))
}
