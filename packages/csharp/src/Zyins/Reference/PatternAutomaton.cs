using System;
using System.Collections.Generic;

namespace Isa.Sdk.Zyins.Reference;

/// <summary>Aho–Corasick automaton: one pass over a text decides which
/// patterns occur in it as ordinal substrings, so the cost is linear in
/// the text plus the total pattern length, however many patterns there
/// are.</summary>
internal sealed class PatternAutomaton
{
  private readonly List<Dictionary<char, int>> _next = new() { new() };
  private readonly List<int> _fail = new() { 0 };
  private readonly List<List<string>> _patterns = new() { new() };

  internal static HashSet<string> PresentIn(string text, IEnumerable<string> patterns)
  {
    var automaton = new PatternAutomaton(patterns);
    var present = new HashSet<string>(StringComparer.Ordinal);
    var reported = new bool[automaton._next.Count];
    var state = 0;
    automaton.Report(state, reported, present);
    foreach (var c in text)
    {
      state = automaton.Step(state, c);
      automaton.Report(state, reported, present);
    }
    return present;
  }

  private PatternAutomaton(IEnumerable<string> patterns)
  {
    foreach (var pattern in patterns)
    {
      var at = 0;
      foreach (var c in pattern)
      {
        if (!_next[at].TryGetValue(c, out var child))
        {
          child = _next.Count;
          _next.Add(new Dictionary<char, int>());
          _fail.Add(0);
          _patterns.Add(new List<string>());
          _next[at][c] = child;
        }
        at = child;
      }
      _patterns[at].Add(pattern);
    }
    LinkFailures();
  }

  // Each node falls back to the node for the longest proper suffix of its
  // path, linked breadth first so parents link before their children.
  // Depth-one nodes keep the root.
  private void LinkFailures()
  {
    var queue = new List<int>(_next[0].Values);
    for (var head = 0; head < queue.Count; head++)
    {
      var parent = queue[head];
      foreach (var edge in _next[parent])
      {
        _fail[edge.Value] = Step(_fail[parent], edge.Key);
        queue.Add(edge.Value);
      }
    }
  }

  private int Step(int state, char c)
  {
    while (true)
    {
      if (_next[state].TryGetValue(c, out var next)) return next;
      if (state == 0) return 0;
      state = _fail[state];
    }
  }

  // Reporting a node reports its whole failure chain, so no chain is
  // walked twice.
  private void Report(int state, bool[] reported, HashSet<string> present)
  {
    while (!reported[state])
    {
      reported[state] = true;
      foreach (var pattern in _patterns[state]) present.Add(pattern);
      if (state == 0) return;
      state = _fail[state];
    }
  }
}
