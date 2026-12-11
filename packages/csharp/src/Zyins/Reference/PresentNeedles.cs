// `Isa.Sdk.Zyins.Reference.PresentNeedles` — reports which needles occur
// as substrings of a text. Walks the text once through an Aho–Corasick
// automaton over the needles, so the cost is the text plus the needles,
// never their product — the autocorrector's submit guard asks about every
// correction a long input raises.
//
// Ordinal, char-wise, matching `string.IndexOf(needle, Ordinal)`. Mirrors
// the Go `presentNeedles` in `zyins/reference/present_needles.go`.

using System;
using System.Collections.Generic;

namespace Isa.Sdk.Zyins.Reference;

internal static class PresentNeedles
{
  public static HashSet<string> In(string text, IEnumerable<string> needles)
  {
    var nodes = Build(needles);
    var present = new HashSet<string>(nodes[0].Ends, StringComparer.Ordinal);
    var state = 0;
    foreach (var c in text)
    {
      state = Step(nodes, state, c);
      // A node already reported has reported its whole fail chain too.
      for (var s = state; s != 0 && !nodes[s].Reported; s = nodes[s].Fail)
      {
        nodes[s].Reported = true;
        present.UnionWith(nodes[s].Ends);
      }
    }
    return present;
  }

  private sealed class Node
  {
    public readonly Dictionary<char, int> Next = new();
    public readonly List<string> Ends = new();
    public int Fail;
    public bool Reported;
  }

  private static List<Node> Build(IEnumerable<string> needles)
  {
    var nodes = new List<Node> { new() };
    foreach (var needle in needles)
    {
      var state = 0;
      foreach (var c in needle)
      {
        if (!nodes[state].Next.TryGetValue(c, out var child))
        {
          child = nodes.Count;
          nodes.Add(new Node());
          nodes[state].Next[c] = child;
        }
        state = child;
      }
      nodes[state].Ends.Add(needle);
    }

    var queue = new List<int>(nodes[0].Next.Values);
    for (var head = 0; head < queue.Count; head++)
    {
      var parent = queue[head];
      foreach (var edge in nodes[parent].Next)
      {
        nodes[edge.Value].Fail = Step(nodes, nodes[parent].Fail, edge.Key);
        queue.Add(edge.Value);
      }
    }
    return nodes;
  }

  /// <summary>Follow the edge for <paramref name="c"/> from
  /// <paramref name="state"/>, falling back along fail links.</summary>
  private static int Step(List<Node> nodes, int state, char c)
  {
    while (true)
    {
      if (nodes[state].Next.TryGetValue(c, out var next)) return next;
      if (state == 0) return 0;
      state = nodes[state].Fail;
    }
  }
}
