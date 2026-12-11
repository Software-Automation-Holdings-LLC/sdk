// <c>DefaultAutocorrector</c> — line-for-line semantic port of
// <c>bpp2.0/src/sah-ui/Input/TextField/useAutocorrect.js</c>.
//
// Algorithm (spec §2):
//   1. Tokenize on whitespace; uppercase every token.
//   2. For windowSize = 1..wordCount, slide every contiguous n-gram.
//   3. Lookup the joined window in <c>typoMap</c>.
//   4. Keyup guard: skip if correction startsWith-includes the input AND
//      the correction is longer (mid-typing extension protection).
//   5. Submit guard: skip if the uppercased input already includes the
//      correction (anti-duplication: "HIGH CHOLESTEROL" stays as-is).
//   6. On match: write the correction into the output slot, mark every
//      covered position as processed, advance windowSize past the match.
//   7. Fill un-corrected positions verbatim.
//   8. Re-join with single-space separator + preserve trailing whitespace.
//
// Diverges from JS in one place by design: the JS uses object-property
// existence checks (<c>typoMap[word] === undefined</c>); C# uses
// dictionary <c>TryGetValue</c>. Semantics match: a missing key skips
// the window.
using System;
using System.Collections.Generic;
using System.Text;

namespace Isa.Sdk.Zyins.Reference;

/// <summary>Reference implementation of <see cref="IAutocorrector"/>.
/// Build with a typoMap (the projection of the
/// <c>spelling_corrections</c> dataset). Clone with overrides to swap a
/// single field without rebuilding the map.</summary>
public sealed class DefaultAutocorrector : IAutocorrector
{
  private static readonly char[] Whitespace = new[] { ' ', '\t', '\n', '\r', '\v', '\f' };

  private readonly IReadOnlyDictionary<string, string> _typoMap;
  private readonly int _maxWindowWords;
  private readonly Action<AutocorrectorAppliedEvent>? _onApplied;

  /// <summary>Build with a typoMap. Keys MUST be uppercased ahead of
  /// time — the JS source already uppercases lookups, so the SDK
  /// expects the consumer to ship an uppercased map.</summary>
  /// <param name="typoMap">From → To. Required, non-null.</param>
  /// <param name="versionTag">Optional catalog version pin.</param>
  /// <param name="onApplied">Optional telemetry callback.</param>
  public DefaultAutocorrector(
      IReadOnlyDictionary<string, string> typoMap,
      string? versionTag = null,
      Action<AutocorrectorAppliedEvent>? onApplied = null)
  {
    _typoMap = typoMap ?? throw new ArgumentNullException(nameof(typoMap));
    _maxWindowWords = LongestKeyWords(typoMap);
    VersionTag = versionTag;
    _onApplied = onApplied;
  }

  /// <inheritdoc/>
  public string? VersionTag { get; }

  /// <summary>Return a copy with selected fields overridden. The
  /// typoMap is shared unless replaced; the callback is replaced
  /// outright (no chaining).</summary>
  public DefaultAutocorrector Clone(
      IReadOnlyDictionary<string, string>? typoMap = null,
      string? versionTag = null,
      Action<AutocorrectorAppliedEvent>? onApplied = null)
      => new(typoMap ?? _typoMap, versionTag ?? VersionTag, onApplied ?? _onApplied);

  /// <inheritdoc/>
  public string Correct(string text, AutocorrectOptions? options = null)
  {
    if (string.IsNullOrEmpty(text)) return text ?? string.Empty;
    var mode = options?.Mode ?? AutocorrectMode.Submit;
    var trailingWhitespace = text.EndsWith(" ", StringComparison.Ordinal) ? " " : string.Empty;
    var upperText = text.ToUpperInvariant();
    var words = upperText.Split(Whitespace, StringSplitOptions.RemoveEmptyEntries);
    if (words.Length == 0) return text;

    var slots = new string?[words.Length];
    var taken = new bool[words.Length];
    var haystack = new SubmitHaystack(upperText, words, this);

    // Windows wider than the widest key cannot match, so the walk stays
    // linear in the input.
    var maxWindow = Math.Min(words.Length, _maxWindowWords);
    for (var numWords = 0; numWords < maxWindow; numWords++)
    {
      for (var i = 0; i < words.Length; i++)
      {
        var end = i + numWords + 1;
        if (end > words.Length) continue;
        var window = string.Join(" ", words, i, numWords + 1);
        if (!_typoMap.TryGetValue(window, out var correction)) continue;
        if (!ShouldCorrect(window, correction, haystack, mode)) continue;

        slots[i] = correction;
        for (var n = 0; n <= numWords && i + n < words.Length; n++)
        {
          taken[i + n] = true;
        }
        _onApplied?.Invoke(new AutocorrectorAppliedEvent(window, correction, numWords + 1, mode));
        numWords += numWords + 1 - 1; // mirror JS `numWords += toAdd.length - 1`
        break;
      }
    }

    var sb = new StringBuilder(text.Length + 16);
    var first = true;
    for (var i = 0; i < words.Length; i++)
    {
      string? piece;
      if (slots[i] is not null) piece = slots[i];
      else if (taken[i]) continue;
      else piece = words[i];
      if (!first) sb.Append(' ');
      sb.Append(piece);
      first = false;
    }
    sb.Append(trailingWhitespace);
    return sb.ToString();
  }

  /// <summary>Word count of the widest key. Words carry no whitespace,
  /// so a window of n words joins to a string with exactly n-1 spaces:
  /// no wider window can equal any key.</summary>
  private static int LongestKeyWords(IReadOnlyDictionary<string, string> typoMap)
  {
    var longest = 0;
    foreach (var key in typoMap.Keys)
    {
      var spaces = 0;
      foreach (var c in key)
      {
        if (c == ' ') spaces++;
      }
      longest = Math.Max(longest, spaces + 1);
    }
    return longest;
  }

  private static bool ShouldCorrect(string window, string correction, SubmitHaystack haystack, AutocorrectMode mode)
  {
    if (mode == AutocorrectMode.Keyup)
    {
      // Skip if correction prefix-extends the input mid-typing.
      var upperCorrection = correction.ToUpperInvariant();
      return !(upperCorrection.IndexOf(window, StringComparison.Ordinal) >= 0
          && correction.Length > window.Length);
    }
    // Submit mode: skip when the upper text already includes the correction
    // verbatim — prevents HIGH CHOLESTEROL → HIGH HIGH CHOLESTEROL.
    return !haystack.Contains(correction);
  }

  /// <summary>Every correction a window of <paramref name="words"/> can
  /// raise: the needles the submit guard can be asked about.</summary>
  private HashSet<string> WindowCorrections(string[] words)
  {
    var corrections = new HashSet<string>(StringComparer.Ordinal);
    var maxWindow = Math.Min(words.Length, _maxWindowWords);
    for (var size = 1; size <= maxWindow; size++)
    {
      for (var i = 0; i + size <= words.Length; i++)
      {
        if (_typoMap.TryGetValue(string.Join(" ", words, i, size), out var correction))
        {
          corrections.Add(correction);
        }
      }
    }
    return corrections;
  }

  /// <summary>Answers the submit guard's substring question for one
  /// <see cref="Correct"/> call. The first question gathers every
  /// correction a window can raise and finds them all in one pass over the
  /// input, so the guard never scans the input once per hit or once per
  /// correction.</summary>
  private sealed class SubmitHaystack
  {
    private readonly string _text;
    private readonly string[] _words;
    private readonly DefaultAutocorrector _corrector;
    private HashSet<string>? _present;

    public SubmitHaystack(string text, string[] words, DefaultAutocorrector corrector)
    {
      _text = text;
      _words = words;
      _corrector = corrector;
    }

    public bool Contains(string correction)
    {
      _present ??= PresentNeedles.In(_text, _corrector.WindowCorrections(_words));
      return _present.Contains(correction);
    }
  }
}
