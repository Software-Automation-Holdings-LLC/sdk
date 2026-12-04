package reference

import (
	"context"
	"strings"
	"testing"
	"time"
)

// A few thousand one-syllable words are a few kilobytes. Correct joins every
// span of every length before the map lookup, so these tests fail while that
// work is unbounded and pass once the same call finishes inside the deadline
// with the normalized text.

const (
	attackWordCount = 4000
	correctDeadline = 2 * time.Second
	attackWord      = "zz"
	probeTypo       = "hyprtension"
	probeCorrected  = "HYPERTENSION"
)

func attackText(separator string) string {
	parts := make([]string, attackWordCount)
	for i := range parts {
		parts[i] = attackWord
	}
	return strings.Join(parts, separator)
}

func normalizedAttack() string {
	parts := make([]string, attackWordCount)
	for i := range parts {
		parts[i] = strings.ToUpper(attackWord)
	}
	return strings.Join(parts, " ")
}

func typoMap() map[string]string {
	return map[string]string{"HYPRTENSION": "HYPERTENSION"}
}

func assertProbe(t *testing.T, ac Autocorrector) {
	t.Helper()
	got := ac.Correct(context.Background(), probeTypo, CorrectOptions{Mode: AutocorrectModeSubmit})
	if got != probeCorrected {
		t.Fatalf("spelling map did not correct the probe: %q", got)
	}
}

func assertBounded(t *testing.T, ac Autocorrector, text string, mode AutocorrectMode, allowed ...string) {
	t.Helper()
	if len(allowed) == 0 {
		allowed = []string{normalizedAttack()}
	}
	done := make(chan string, 1)
	go func() {
		done <- ac.Correct(context.Background(), text, CorrectOptions{Mode: mode})
	}()
	select {
	case <-time.After(correctDeadline):
		t.Fatalf("Correct still running after %s on %d words (%d bytes), mode %s",
			correctDeadline, attackWordCount, len(text), mode)
	case got := <-done:
		for _, want := range allowed {
			if got == want {
				return
			}
		}
		t.Fatalf("Correct returned %d bytes, want the normalized text (%d bytes)", len(got), len(allowed[0]))
	}
}

func TestDefaultAutocorrector_ThousandsOfShortWordsStayWithinDeadline(t *testing.T) {
	for _, mode := range []AutocorrectMode{AutocorrectModeSubmit, AutocorrectModeKeyup} {
		t.Run(string(mode), func(t *testing.T) {
			ac := NewDefaultAutocorrector(typoMap())
			assertProbe(t, ac)
			assertBounded(t, ac, attackText(" "), mode)
		})
	}
}

func TestDefaultAutocorrector_NewlineSeparatedWordsStayWithinDeadline(t *testing.T) {
	ac := NewDefaultAutocorrector(typoMap())
	assertProbe(t, ac)
	assertBounded(t, ac, attackText("\n"), AutocorrectModeSubmit)
}

func TestDefaultAutocorrector_LeadingTypoDoesNotUnlockUnboundedTail(t *testing.T) {
	var applied int
	ac := NewDefaultAutocorrector(typoMap(), WithAutocorrectorOnApplied(func(AutocorrectEvent) {
		applied++
	}))
	assertProbe(t, ac)
	applied = 0
	text := probeTypo + " " + attackText(" ")
	rest := normalizedAttack()
	assertBounded(t, ac, text, AutocorrectModeSubmit,
		probeCorrected+" "+rest,
		strings.ToUpper(probeTypo)+" "+rest,
	)
	if applied != 0 && applied != 1 {
		t.Fatalf("onApplied calls = %d, want 0 or 1", applied)
	}
}

func TestDefaultAutocorrector_CloneKeepsTheBound(t *testing.T) {
	ac := NewDefaultAutocorrector(typoMap()).Clone()
	assertProbe(t, ac)
	assertBounded(t, ac, attackText("\t"), AutocorrectModeKeyup)
}
