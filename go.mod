// Unified ISA SDK for Go.
//
// Published as a single module: github.com/Software-Automation-Holdings-LLC/sdk
//
// Layout:
//
//	core/      — Auth, errors, Envelope, transport, debug, replay
//	zyins/     — Prequalify, Quote, datasets, namespace
//	rapidsign/ — Documents, webhooks, awaitSignature
//	proxy/     — Algosure verifier, raw-call transport
//
// Consumers depend on the root module and import sub-packages:
//
//	import (
//	    sdk "github.com/Software-Automation-Holdings-LLC/sdk"
//	    "github.com/Software-Automation-Holdings-LLC/sdk/zyins"
//	)
//
// See SDK_DESIGN.md §0 for consolidation rationale.

module github.com/Software-Automation-Holdings-LLC/sdk

go 1.26.1

require golang.org/x/sync v0.25.0

require golang.org/x/text v0.44.0
