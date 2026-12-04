package reference

// presentSubstrings reports which patterns occur in text as substrings.
//
// It is an Aho–Corasick automaton: a single pass over text decides every
// pattern, so the cost is linear in len(text) plus the total pattern length,
// however many patterns there are.
func presentSubstrings(text string, patterns []string) map[string]bool {
	automaton := newPatternAutomaton(patterns)
	present := make(map[string]bool, len(patterns))
	reported := make([]bool, len(automaton.nodes))
	state := 0
	automaton.report(state, reported, present)
	for i := 0; i < len(text); i++ {
		state = automaton.step(state, text[i])
		automaton.report(state, reported, present)
	}
	return present
}

type patternNode struct {
	next     map[byte]int
	fail     int
	patterns []string
}

type patternAutomaton struct {
	nodes []patternNode
}

func newPatternAutomaton(patterns []string) *patternAutomaton {
	a := &patternAutomaton{nodes: []patternNode{{next: map[byte]int{}}}}
	for _, pattern := range patterns {
		at := 0
		for i := 0; i < len(pattern); i++ {
			child, ok := a.nodes[at].next[pattern[i]]
			if !ok {
				child = len(a.nodes)
				a.nodes = append(a.nodes, patternNode{next: map[byte]int{}})
				a.nodes[at].next[pattern[i]] = child
			}
			at = child
		}
		a.nodes[at].patterns = append(a.nodes[at].patterns, pattern)
	}
	a.linkFailures()
	return a
}

// linkFailures points every node at the node for the longest proper suffix
// of its path, breadth first so each parent is linked before its children.
// Depth-one nodes keep the root.
func (a *patternAutomaton) linkFailures() {
	queue := make([]int, 0, len(a.nodes))
	for _, child := range a.nodes[0].next {
		queue = append(queue, child)
	}
	for head := 0; head < len(queue); head++ {
		parent := queue[head]
		for b, child := range a.nodes[parent].next {
			a.nodes[child].fail = a.step(a.nodes[parent].fail, b)
			queue = append(queue, child)
		}
	}
}

func (a *patternAutomaton) step(state int, b byte) int {
	for {
		if next, ok := a.nodes[state].next[b]; ok {
			return next
		}
		if state == 0 {
			return 0
		}
		state = a.nodes[state].fail
	}
}

// report marks every pattern that ends at state. A node's failure chain is
// walked at most once in total: reporting a node reports its whole chain.
func (a *patternAutomaton) report(state int, reported []bool, present map[string]bool) {
	for !reported[state] {
		reported[state] = true
		for _, pattern := range a.nodes[state].patterns {
			present[pattern] = true
		}
		if state == 0 {
			return
		}
		state = a.nodes[state].fail
	}
}
