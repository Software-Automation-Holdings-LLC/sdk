package cases

import (
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"testing"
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

func placeholderRecallToken() string {
	return base64.RawURLEncoding.EncodeToString(bytes.Repeat([]byte{0x33}, dataKeyBytes))
}

// gcmTagLen is the tag length cipher.NewGCM uses. A nonce of this many
// bytes is still the wrong size for Open.
const gcmTagLen = 16

func getEnvelope(nonceLen int) []byte {
	ciphertext := base64.StdEncoding.EncodeToString([]byte{0x01, 0x02, 0x03, 0x04})
	tag := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0x22}, gcmTagLen))
	return []byte(fmt.Sprintf(
		`{"data":{"product":"zyins","ciphertext":%q,"iv":%q,"tag":%q}}`,
		ciphertext, nonceWire(nonceLen), tag,
	))
}

func TestGet_NonceLength_ReturnsNotFound(t *testing.T) {
	if len(nonceWire(gcmNonceBytes)) != len(nonceWire(gcmNonceBytes-1)) {
		t.Fatal("11-byte and 12-byte nonces no longer share an encoded length")
	}
	const caseID = "case-id"
	for _, n := range []int{0, 1, gcmNonceBytes - 2, gcmNonceBytes - 1, gcmNonceBytes + 1, gcmTagLen, dataKeyBytes} {
		t.Run(fmt.Sprintf("decoded_%d_bytes", n), func(t *testing.T) {
			defer failOnPanic(t)
			doer := &fakeDoer{getResp: getEnvelope(n)}
			_, err := NewZeroKnowledgeCaseStorage(doer).Get(context.Background(), caseID, placeholderRecallToken())
			if doer.getPath != "/v1/cases/"+caseID {
				t.Fatalf("Get path = %q, want /v1/cases/%s", doer.getPath, caseID)
			}
			if !errors.Is(err, ErrNotFound) {
				t.Fatalf("Get err = %v, want ErrNotFound", err)
			}
		})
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

// TestGet_NonceLength_DoesNotKillProcess runs Get in a child process.
// The testing harness recovers a panic on the test goroutine, so only a
// child that actually exits can show the nonce takes the process down.
func TestGet_NonceLength_DoesNotKillProcess(t *testing.T) {
	const caseID = "case-id"
	if os.Getenv("SDK_CASE_NONCE_CHILD") == "get" {
		doer := &fakeDoer{getResp: getEnvelope(gcmNonceBytes - 1)}
		done := make(chan error, 1)
		go func() {
			_, err := NewZeroKnowledgeCaseStorage(doer).Get(context.Background(), caseID, placeholderRecallToken())
			done <- err
		}()
		err := <-done
		if doer.getPath != "/v1/cases/"+caseID || !errors.Is(err, ErrNotFound) {
			fmt.Fprintf(os.Stderr, "path %q err %v\n", doer.getPath, err)
			os.Exit(1)
		}
		os.Exit(0)
	}

	cmd := exec.Command(os.Args[0], "-test.run=^TestGet_NonceLength_DoesNotKillProcess$")
	cmd.Env = append(os.Environ(), "SDK_CASE_NONCE_CHILD=get")
	out, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("recalling a case whose nonce is not %d bytes killed the process: %v\n%s", gcmNonceBytes, err, out)
	}
}
