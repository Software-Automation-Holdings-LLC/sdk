package zyins

import (
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"testing"

	"github.com/Software-Automation-Holdings-LLC/sdk/zyins/cases"
)

// gcmNonceLen is the nonce length cipher.NewGCM requires. It is repeated
// here because the storage package does not export it. Eleven bytes encode
// to the same 16 characters as twelve, so a check of the wire string still
// hands AES-GCM the decoded slice.
const (
	gcmNonceLen    = 12
	gcmTagLen      = 16
	recallKeyBytes = 32
)

func nonceWire(n int) string {
	if n == 0 {
		return ""
	}
	return base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0x11}, n))
}

func placeholderRecallToken() string {
	return base64.RawURLEncoding.EncodeToString(bytes.Repeat([]byte{0x33}, recallKeyBytes))
}

func envelopeBody(nonceLen int) string {
	ciphertext := base64.StdEncoding.EncodeToString([]byte{0x01, 0x02, 0x03, 0x04})
	tag := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0x22}, gcmTagLen))
	return fmt.Sprintf(
		`{"data":{"product":"zyins","ciphertext":%q,"iv":%q,"tag":%q}}`,
		ciphertext, nonceWire(nonceLen), tag,
	)
}

// serveRecall returns the envelope only for the case id the caller named.
func serveRecall(caseID, body string) *httptest.Server {
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1/cases/"+caseID {
			http.Error(w, "wrong case", http.StatusNotFound)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(body))
	}))
}

func TestCasesRecallAndOpen_NonceLength_ReturnsNotFound(t *testing.T) {
	const caseID = "case-id"
	token := placeholderRecallToken()
	opens := []struct {
		name string
		call func(*Client) error
	}{
		{"recall", func(c *Client) error {
			_, err := c.Cases.Recall(context.Background(), caseID, token)
			return err
		}},
		{"open", func(c *Client) error {
			_, err := c.Cases.Open(context.Background(), caseID, token)
			return err
		}},
	}
	for _, n := range []int{0, 1, gcmNonceLen - 1, gcmNonceLen + 1, gcmTagLen} {
		for _, op := range opens {
			t.Run(fmt.Sprintf("%s_decoded_%d_bytes", op.name, n), func(t *testing.T) {
				defer failOnPanic(t)
				server := serveRecall(caseID, envelopeBody(n))
				t.Cleanup(server.Close)
				if err := op.call(newTestClient(t, server)); !errors.Is(err, cases.ErrNotFound) {
					t.Fatalf("%s err = %v, want ErrNotFound", op.name, err)
				}
			})
		}
	}
}

// failOnPanic turns a panic on this goroutine into a test failure so one
// nonce length cannot abort the rest of the suite. The child-process test
// does not use it: there the panic has to take the process down.
func failOnPanic(t *testing.T) {
	t.Helper()
	if recovered := recover(); recovered != nil {
		t.Fatalf("panic: %v", recovered)
	}
}

// TestCasesRecall_NonceLength_DoesNotKillProcess runs Recall in a child
// process. The testing harness recovers a panic on the test goroutine, so
// only a child that actually exits can show the nonce takes the process down.
func TestCasesRecall_NonceLength_DoesNotKillProcess(t *testing.T) {
	const caseID = "case-id"
	if os.Getenv("SDK_CASE_NONCE_CHILD") == "recall" {
		server := serveRecall(caseID, envelopeBody(gcmNonceLen-1))
		defer server.Close()
		client := newTestClient(t, server)
		done := make(chan error, 1)
		go func() {
			_, err := client.Cases.Recall(context.Background(), caseID, placeholderRecallToken())
			done <- err
		}()
		if err := <-done; !errors.Is(err, cases.ErrNotFound) {
			fmt.Fprintf(os.Stderr, "Recall err = %v\n", err)
			os.Exit(1)
		}
		os.Exit(0)
	}

	cmd := exec.Command(os.Args[0], "-test.run=^TestCasesRecall_NonceLength_DoesNotKillProcess$")
	cmd.Env = append(os.Environ(), "SDK_CASE_NONCE_CHILD=recall")
	out, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("recalling a case whose nonce is not %d bytes killed the process: %v\n%s", gcmNonceLen, err, out)
	}
}
