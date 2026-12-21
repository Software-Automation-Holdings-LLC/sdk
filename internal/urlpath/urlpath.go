// Package urlpath turns caller-supplied identifiers into request path
// segments. Every SDK call that names a resource by id in its URL path
// goes through [Segment], so an id can only ever address that resource.
package urlpath

import (
	"fmt"
	"net/url"
	"strings"
)

// Segment returns value escaped as exactly one URL path segment.
//
// Escaping alone is not enough: [url.PathEscape] leaves "." and ".."
// intact, and HTTP clients and servers collapse those dot segments into
// a different path. A value containing "/" names more than one segment
// even once escaped, because some servers decode %2F before routing.
// Segment refuses all three, and the empty value, rather than send them.
func Segment(value string) (string, error) {
	if value == "" || value == "." || value == ".." || strings.Contains(value, "/") {
		return "", fmt.Errorf("%q is not a single URL path segment", value)
	}
	return url.PathEscape(value), nil
}
