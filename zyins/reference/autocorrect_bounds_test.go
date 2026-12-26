package reference_test

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/Software-Automation-Holdings-LLC/sdk/zyins/reference"
)

const (
	attackWordCount = 1600
	maxAttack       = 400 * time.Millisecond
	phraseTypo      = "HIGH BLOOD PRESURE"
	phraseFix       = "HIGH BLOOD PRESSURE"
	wordTypo        = "HYPRTENSION"
	wordFix         = "HYPERTENSION"
)

// Client.Autocorrector and sdk.AutocorrectorFactory.Create both construct
// a DefaultAutocorrector. The cubic joins live in Correct.
func TestDefaultAutocorrector_ManyWords_StaysBounded(t *testing.T) {
	ac := reference.NewDefaultAutocorrector(map[string]string{
		phraseTypo: phraseFix,
		wordTypo:   wordFix,
	})
	ctx := context.Background()

	if got := ac.Correct(ctx, "high blood presure", reference.CorrectOptions{Mode: reference.AutocorrectModeSubmit}); got != phraseFix {
		t.Fatalf("phrase correction = %q", got)
	}
	if got := ac.Correct(ctx, "hyprtension", reference.CorrectOptions{Mode: reference.AutocorrectModeKeyup}); got != wordFix {
		t.Fatalf("keyup correction = %q", got)
	}

	text := strings.Join(repeatWord("aa", attackWordCount), " ")
	for _, mode := range []reference.AutocorrectMode{reference.AutocorrectModeSubmit, reference.AutocorrectModeKeyup} {
		started := time.Now()
		_ = ac.Correct(ctx, text, reference.CorrectOptions{Mode: mode})
		elapsed := time.Since(started)
		if elapsed >= maxAttack {
			t.Errorf("mode %s spent %s on %d words", mode, elapsed, attackWordCount)
		}
	}
}

func repeatWord(word string, count int) []string {
	words := make([]string, count)
	for i := range words {
		words[i] = word
	}
	return words
}
