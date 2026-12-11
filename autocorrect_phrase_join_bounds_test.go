package sdk

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/Software-Automation-Holdings-LLC/sdk/zyins/reference"
)

// isa.autocorrector.create is the kernel factory. It returns the same
// phrase-join corrector, so a few thousand short words must finish here too.

func TestAutocorrectorCreate_ThousandsOfShortWordsStayWithinDeadline(t *testing.T) {
	const wordCount = 4000
	const deadline = 2 * time.Second

	corrector := new(Isa).Autocorrector().Create(map[string]string{
		"HYPRTENSION": "HYPERTENSION",
	})
	probe := corrector.Correct(context.Background(), "hyprtension", reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	})
	if probe != "HYPERTENSION" {
		t.Fatalf("kernel spelling map did not correct the probe: %q", probe)
	}

	parts := make([]string, wordCount)
	for i := range parts {
		parts[i] = "zz"
	}
	text := strings.Join(parts, " ")
	want := strings.ToUpper(text)

	done := make(chan string, 1)
	go func() {
		done <- corrector.Correct(context.Background(), text, reference.CorrectOptions{
			Mode: reference.AutocorrectModeSubmit,
		})
	}()
	select {
	case <-time.After(deadline):
		t.Fatalf("isa.autocorrector.create Correct still running after %s on %d words (%d bytes)",
			deadline, wordCount, len(text))
	case got := <-done:
		if got != want {
			t.Fatalf("Correct returned %d bytes, want normalized %d bytes", len(got), len(want))
		}
	}
}
