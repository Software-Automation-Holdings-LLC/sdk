package urlpath

import "testing"

func TestSegment_SingleSegment_ReturnsEscapedValue(t *testing.T) {
	cases := map[string]string{
		"case_abc":         "case_abc",
		"Mutual of Omaha":  "Mutual%20of%20Omaha",
		"case?x=1":         "case%3Fx=1",
		"case#frag":        "case%23frag",
		"%2e%2e":           "%252e%252e",
		"...":              "...",
		`back\slash`:       "back%5Cslash",
		"sha256:abc123def": "sha256:abc123def",
	}
	for in, want := range cases {
		got, err := Segment(in)
		if err != nil {
			t.Fatalf("Segment(%q) error = %v, want nil", in, err)
		}
		if got != want {
			t.Fatalf("Segment(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestSegment_ValueThatIsNotOneSegment_ReturnsError(t *testing.T) {
	for _, in := range []string{"", ".", "..", "a/b", "/", "/v1/licenses", "../licenses", "%2e%2e/v1"} {
		if got, err := Segment(in); err == nil {
			t.Fatalf("Segment(%q) = %q, want error", in, got)
		}
	}
}
