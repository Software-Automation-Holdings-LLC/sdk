package zyins

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/Software-Automation-Holdings-LLC/sdk/zyins/reference"
)

const (
	clientAttackWordCount = 4000
	clientCorrectDeadline = 2 * time.Second
)

// Client.Autocorrector builds the default corrector from the bundle spelling
// table. The same few-kilobyte paste must finish within the deadline there.

const phraseJoinBundleJSON = `{
  "object": "datasets_catalog",
  "data": {
    "catalog_version": "fixture-3.0",
    "datasets": {
      "conditions": {
        "version": "fixture-c1",
        "item_count": 1,
        "items": [
          {"id": "HIGHBLOODPRESSURE", "name": "High Blood Pressure"}
        ]
      },
      "medications": {"version": "fixture-m1", "item_count": 0, "items": []},
      "spelling_corrections": {
        "version": "fixture-s1",
        "item_count": 1,
        "items": [
          {"id": "spl_001", "from": "HYPRTENSION", "to": "HYPERTENSION"}
        ]
      }
    }
  }
}`

func phraseJoinClient(t *testing.T) *Client {
	t.Helper()
	source := NewFileDatasetSourceWith("/virtual/reference-bundle.json", func(string) ([]byte, error) {
		return []byte(phraseJoinBundleJSON), nil
	})
	token := strings.Join([]string{"isa", "test", "placeholder"}, "_")
	client, err := NewClient(
		WithToken(token),
		WithBaseURL("https://example.test"),
		WithDatasetSource(source),
	)
	if err != nil {
		t.Fatalf("NewClient: %v", err)
	}
	client.doer = explodingDoer{}
	return client
}

func TestClientAutocorrector_ThousandsOfShortWordsStayWithinDeadline(t *testing.T) {
	client := phraseJoinClient(t)
	corrector, err := client.Autocorrector(context.Background())
	if err != nil {
		t.Fatalf("Autocorrector: %v", err)
	}
	probe := corrector.Correct(context.Background(), "hyprtension", reference.CorrectOptions{
		Mode: reference.AutocorrectModeSubmit,
	})
	if probe != "HYPERTENSION" {
		t.Fatalf("bundle spelling map did not correct the probe: %q", probe)
	}

	parts := make([]string, clientAttackWordCount)
	for i := range parts {
		parts[i] = "zz"
	}
	text := strings.Join(parts, " ")
	want := strings.ToUpper(text)

	done := make(chan string, 1)
	go func() {
		done <- corrector.Correct(context.Background(), text, reference.CorrectOptions{
			Mode: reference.AutocorrectModeKeyup,
		})
	}()
	select {
	case <-time.After(clientCorrectDeadline):
		t.Fatalf("Client.Autocorrector Correct still running after %s on %d words (%d bytes)",
			clientCorrectDeadline, len(parts), len(text))
	case got := <-done:
		if got != want {
			t.Fatalf("Correct returned %d bytes, want normalized %d bytes", len(got), len(want))
		}
	}
}
