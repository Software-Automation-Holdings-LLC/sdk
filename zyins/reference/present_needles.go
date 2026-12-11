package reference

// presentNeedles reports which needles occur as substrings of text. It
// walks text once through an Aho–Corasick automaton over the needles, so
// the cost is the text plus the needles, never their product.
func presentNeedles(text string, needles []string) map[string]bool {
	present := make(map[string]bool, len(needles))
	nodes := buildNeedleTrie(needles)
	state := 0
	for i := 0; i < len(text); i++ {
		state = nodes.step(state, text[i])
		// A node already reported has reported its whole fail chain too.
		for s := state; s != 0 && !nodes[s].reported; s = nodes[s].fail {
			nodes[s].reported = true
			for _, needle := range nodes[s].ends {
				present[needle] = true
			}
		}
	}
	for _, needle := range nodes[0].ends {
		present[needle] = true
	}
	return present
}

type needleNode struct {
	next     map[byte]int
	fail     int
	ends     []string
	reported bool
}

type needleTrie []needleNode

func buildNeedleTrie(needles []string) needleTrie {
	nodes := needleTrie{{next: map[byte]int{}}}
	for _, needle := range needles {
		state := 0
		for i := 0; i < len(needle); i++ {
			child, ok := nodes[state].next[needle[i]]
			if !ok {
				nodes = append(nodes, needleNode{next: map[byte]int{}})
				child = len(nodes) - 1
				nodes[state].next[needle[i]] = child
			}
			state = child
		}
		nodes[state].ends = append(nodes[state].ends, needle)
	}
	queue := make([]int, 0, len(nodes))
	for _, child := range nodes[0].next {
		queue = append(queue, child)
	}
	for head := 0; head < len(queue); head++ {
		parent := queue[head]
		for b, child := range nodes[parent].next {
			nodes[child].fail = nodes.step(nodes[parent].fail, b)
			queue = append(queue, child)
		}
	}
	return nodes
}

// step follows the edge for b from state, falling back along fail links.
func (nodes needleTrie) step(state int, b byte) int {
	for {
		if next, ok := nodes[state].next[b]; ok {
			return next
		}
		if state == 0 {
			return 0
		}
		state = nodes[state].fail
	}
}
