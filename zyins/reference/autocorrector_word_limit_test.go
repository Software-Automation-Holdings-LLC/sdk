package reference_test

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/Software-Automation-Holdings-LLC/sdk/zyins/reference"
)

// MaxWords is the inclusive cap. One more token must come back unchanged,
// and a long run must not spend its time joining n-gram windows.
const (
	maxWords    = 64
	attackWords = 1500
	timeBound   = 750 * time.Millisecond
)

func TestCorrect_AtWordLimit_StillAppliesTheTypo(t *testing.T) {
	ac := reference.NewDefaultAutocorrector(map[string]string{
		"HYPRTENSION": "HYPERTENSION",
	})
	text := words("hyprtension", 1) + " " + words("ok", maxWords-1)
	want := words("HYPERTENSION", 1) + " " + words("OK", maxWords-1)

	got := ac.Correct(context.Background(), text, reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	})
	if got != want {
		t.Fatalf("at the word limit: got %q", got)
	}
	cloned := ac.Clone()
	if cloned.Correct(context.Background(), text, reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	}) != want {
		t.Fatal("clone dropped the typo at the word limit")
	}
}

func TestCorrect_OnePastWordLimit_ReturnsTheOriginalText(t *testing.T) {
	ac := reference.NewDefaultAutocorrector(map[string]string{"ZZ": "FIXED"})
	text := words("zz", maxWords+1)
	for _, mode := range []reference.AutocorrectMode{
		reference.AutocorrectModeSubmit,
		reference.AutocorrectModeKeyup,
	} {
		got := ac.Correct(context.Background(), text, reference.CorrectOptions{Mode: mode})
		if got != text {
			t.Fatalf("mode %s rewrote over-limit text: %q", mode, got)
		}
	}
}

func TestCorrect_OnePastWordLimit_DoesNotEmitApplied(t *testing.T) {
	applied := 0
	ac := reference.NewDefaultAutocorrector(map[string]string{"ZZ": "FIXED"},
		reference.WithAutocorrectorOnApplied(func(reference.AutocorrectEvent) { applied++ }))
	text := words("zz", maxWords+1) + " "

	got := ac.Correct(context.Background(), text, reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	})
	if got != text {
		t.Fatalf("rewrote over-limit text: %q", got)
	}
	if applied != 0 {
		t.Fatalf("onApplied fired %d times for text that must be returned unchanged", applied)
	}
}

func TestCorrect_UnmatchedMap_AttackSizedInput_ReturnsOriginalWithinBound(t *testing.T) {
	ac := reference.NewDefaultAutocorrector(map[string]string{"NOMATCH": "NONE"})
	text := strings.Join(repeat("zz", attackWords), "\t")
	// Short call warms nothing that changes the cost; it does prove the
	// same value is the one the long call uses.
	ac.Correct(context.Background(), "ok", reference.CorrectOptions{})

	done := make(chan string, 1)
	go func() {
		done <- ac.Correct(context.Background(), text, reference.CorrectOptions{
			Mode: reference.AutocorrectModeSubmit,
		})
	}()
	select {
	case got := <-done:
		if got != text {
			t.Fatalf("attack text was rewritten (%d bytes)", len(got))
		}
	case <-time.After(timeBound):
		t.Fatalf("Correct was still joining windows after %s", timeBound)
	}
}

func words(token string, count int) string {
	return strings.Join(repeat(token, count), " ")
}

func repeat(token string, count int) []string {
	out := make([]string, count)
	for i := range out {
		out[i] = token
	}
	return out
}
