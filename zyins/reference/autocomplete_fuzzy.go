package reference

// fuzzyFallbackThreshold is the substring-hit count at or below which the
// typo-tolerant fallback fires. Mirrors the TS reference: a typo-recovery
// pass only earns its keep when literal matching comes up nearly empty.
const fuzzyFallbackThreshold = 1

// autocompleteFuzzyThreshold is the edit-distance ceiling for the
// autocomplete fuzzy band, by query-unit length. One wider than the
// FuzzyMatchAlgorithm single-result band in the medium range: autocomplete
// shows a RANKED list with fuzzy hits in the strict lowest bucket, so a
// slightly looser net is safe and catches double-edit transpositions the
// match path rejects ("chrons" → "crohns" is OSA distance 2).
func autocompleteFuzzyThreshold(unitLength int) int {
	if unitLength < fuzzyShortLen {
		return 1
	}
	return maxEditDistance
}

// collectFuzzyAutocomplete recovers typo'd queries. For each kind-filtered
// candidate not already placed by the literal prefilter, the query matches
// when ANY candidate token clears the bar against the corresponding query
// unit — Damerau-OSA within the length band OR Double-Metaphone equality.
// Per-token matching keeps a short query ("chrons") from being swamped by the
// edit distance of a long name ("CROHNSDISEASE"). Reuses the same primitives
// as FuzzyMatchAlgorithm for cross-language parity.
//
// Catalog names share most of their tokens ("ACID", "HYDROCHLORIDE"), so
// each distinct token is judged once per call: one phonetic encoding and one
// distance check per query unit, whatever the number of names it appears in.
func collectFuzzyAutocomplete(queryKey string, wordsInInput []string, candidates, alreadyMatched []CandidateConcept) []CandidateConcept {
	if len(queryKey) == 0 {
		return nil
	}
	matched := make(map[string]struct{}, len(alreadyMatched))
	for _, c := range alreadyMatched {
		matched[autocompleteScoreKey(c)] = struct{}{}
	}
	queryUnits := wordsInInput
	if len(wordsInInput) <= 1 {
		queryUnits = []string{queryKey}
	}
	queryCodes := make(map[string]struct{}, len(queryUnits))
	for _, u := range queryUnits {
		if code := doubleMetaphone(u).primary; code != "" {
			queryCodes[code] = struct{}{}
		}
	}
	tokenVerdicts := make(map[string]bool)
	out := make([]CandidateConcept, 0)
	for _, c := range candidates {
		if _, ok := matched[autocompleteScoreKey(c)]; ok {
			continue
		}
		for _, token := range tokenizeAutocomplete(c.Name) {
			verdict, judged := tokenVerdicts[token]
			if !judged {
				verdict = fuzzyMatchesToken(queryUnits, queryCodes, token)
				tokenVerdicts[token] = verdict
			}
			if verdict {
				out = append(out, c)
				break
			}
		}
	}
	return out
}

func fuzzyMatchesToken(queryUnits []string, queryCodes map[string]struct{}, token string) bool {
	for _, unit := range queryUnits {
		threshold := autocompleteFuzzyThreshold(len(unit))
		if optimalStringAlignmentDistance(unit, token, threshold) <= threshold {
			return true
		}
	}
	_, ok := queryCodes[doubleMetaphone(token).primary]
	return ok
}
