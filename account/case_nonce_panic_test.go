package account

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
	"time"

	"github.com/Software-Automation-Holdings-LLC/sdk/core/license"
)

// nonceWire is the standard-base64 form of n 0x11 bytes. Eleven bytes and
// twelve bytes both encode to 16 characters, so a check of the wire string
// still hands AES-GCM the decoded slice.
func nonceWire(n int) string {
	if n == 0 {
		return ""
	}
	return base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0x11}, n))
}

func placeholderFragmentKey() string {
	return base64.RawURLEncoding.EncodeToString([]byte("0123456789abcdef"))
}

func envelopeBody(nonceLen int) string {
	ciphertext := base64.StdEncoding.EncodeToString([]byte{0x01, 0x02, 0x03, 0x04})
	tag := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0x22}, caseTagBytes))
	return fmt.Sprintf(
		`{"data":{"product":"zyins","ciphertext":%q,"iv":%q,"tag":%q}}`,
		ciphertext, nonceWire(nonceLen), tag,
	)
}

func envelopeForNonce(nonceLen int) CaseEnvelope {
	return CaseEnvelope{
		Ciphertext: base64.StdEncoding.EncodeToString([]byte{0x01, 0x02, 0x03, 0x04}),
		IV:         nonceWire(nonceLen),
		Tag:        base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0x22}, caseTagBytes)),
	}
}

func openClient(t *testing.T, baseURL string) *Client {
	t.Helper()
	fixed := func() time.Time { return time.Unix(1_700_000_000, 0).UTC() }
	client, err := NewClient(
		Auth{
			LicenseKey: "lk",
			OrderID:    "ABC-123-XYZ",
			Email:      "agent@example.com",
			DeviceID:   "dev",
		},
		WithBaseURL(baseURL),
		WithClock(license.Clock(fixed)),
	)
	if err != nil {
		t.Fatalf("NewClient: %v", err)
	}
	return client
}

// serveCase returns the envelope only for the case id the share link names.
// Any other path is a 404, so a decrypt that ran against a different case
// cannot satisfy the test.
func serveCase(caseID, body string) *httptest.Server {
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1/case/"+caseID {
			http.Error(w, "wrong case", http.StatusNotFound)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(body))
	}))
}

func TestDecryptCase_NonceLength_ReturnsDecryptError(t *testing.T) {
	if len(nonceWire(caseIVBytes)) != len(nonceWire(caseIVBytes-1)) {
		t.Fatal("11-byte and 12-byte nonces no longer share an encoded length")
	}
	for _, n := range []int{0, 1, caseIVBytes - 2, caseIVBytes - 1, caseIVBytes + 1, caseTagBytes, caseTagBytes * 2} {
		t.Run(fmt.Sprintf("decoded_%d_bytes", n), func(t *testing.T) {
			defer failOnPanic(t)
			_, err := DecryptCase("zyins", envelopeForNonce(n), placeholderFragmentKey())
			if !errors.Is(err, ErrCaseDecrypt) {
				t.Fatalf("DecryptCase err = %v, want ErrCaseDecrypt", err)
			}
		})
	}
}

func TestCasesOpen_NonceLength_ReturnsDecryptError(t *testing.T) {
	const caseID = "case-id"
	link := AssembleLink("https://viewer.example", caseID, placeholderFragmentKey())
	for _, n := range []int{1, caseIVBytes - 2, caseIVBytes - 1, caseIVBytes + 1, caseTagBytes, 32} {
		t.Run(fmt.Sprintf("decoded_%d_bytes", n), func(t *testing.T) {
			defer failOnPanic(t)
			server := serveCase(caseID, envelopeBody(n))
			t.Cleanup(server.Close)
			_, err := openClient(t, server.URL).Cases.Open(context.Background(), link)
			if !errors.Is(err, ErrCaseDecrypt) {
				t.Fatalf("Cases.Open err = %v, want ErrCaseDecrypt", err)
			}
		})
	}
}

// failOnPanic turns a panic on this goroutine into a test failure so one
// nonce length cannot abort the rest of the suite. The child-process tests
// do not use it: there the panic has to take the process down.
func failOnPanic(t *testing.T) {
	t.Helper()
	if recovered := recover(); recovered != nil {
		t.Fatalf("panic: %v", recovered)
	}
}

// TestCasesOpen_NonceLength_DoesNotKillProcess runs Open in a child process.
// The testing harness recovers a panic on the test goroutine, so only a
// child that actually exits can show the nonce takes the process down.
func TestCasesOpen_NonceLength_DoesNotKillProcess(t *testing.T) {
	const caseID = "case-id"
	if os.Getenv("SDK_CASE_NONCE_CHILD") == "open" {
		server := serveCase(caseID, envelopeBody(caseIVBytes-1))
		defer server.Close()
		client := openClient(t, server.URL)
		link := AssembleLink("https://viewer.example", caseID, placeholderFragmentKey())
		done := make(chan error, 1)
		go func() {
			_, err := client.Cases.Open(context.Background(), link)
			done <- err
		}()
		if err := <-done; !errors.Is(err, ErrCaseDecrypt) {
			fmt.Fprintf(os.Stderr, "Cases.Open err = %v\n", err)
			os.Exit(1)
		}
		os.Exit(0)
	}

	cmd := exec.Command(os.Args[0], "-test.run=^TestCasesOpen_NonceLength_DoesNotKillProcess$")
	cmd.Env = append(os.Environ(), "SDK_CASE_NONCE_CHILD=open")
	out, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("opening a share link whose nonce is not %d bytes killed the process: %v\n%s", caseIVBytes, err, out)
	}
}
