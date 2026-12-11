using System.Diagnostics;
using Isa.Sdk.Zyins.Reference;
using Xunit;

namespace Isa.Sdk.Tests;

/// <summary>
/// Spec for the cubic n-gram join in autocorrect. These tests fail until
/// word count, input length, and n-gram width are capped before every span
/// is joined. Past a cap, normalized text or a validation error is
/// acceptable. A multi-word catalog key must still correct.
/// </summary>
public sealed class AutocorrectBoundsTests
{
  private const int AttackWordCount = 1600;
  private const long MaxAttackMs = 400;
  private const string PhraseTypo = "HIGH BLOOD PRESURE";
  private const string PhraseFix = "HIGH BLOOD PRESSURE";
  private const string WordTypo = "HYPRTENSION";
  private const string WordFix = "HYPERTENSION";

  [Fact]
  public void Create_correct_stays_bounded_for_submit_and_keyup()
  {
    var corrector = IsaClient.Autocorrector.Create(new Dictionary<string, string>
    {
      [PhraseTypo] = PhraseFix,
      [WordTypo] = WordFix,
    });

    Assert.Equal(PhraseFix, corrector.Correct("high blood presure", new AutocorrectOptions(AutocorrectMode.Submit)));
    Assert.Equal(WordFix, corrector.Correct("hyprtension", new AutocorrectOptions(AutocorrectMode.Keyup)));

    var direct = new DefaultAutocorrector(new Dictionary<string, string>
    {
      [WordTypo] = WordFix,
    });
    var failures = new List<string>
    {
      Measure(direct, AutocorrectMode.Submit),
      Measure(corrector, AutocorrectMode.Keyup),
    };
    var missed = string.Join(" ", failures.Where(static failure => failure.Length > 0));
    Assert.True(missed.Length == 0, missed);
  }

  private static string Measure(IAutocorrector corrector, AutocorrectMode mode)
  {
    var text = string.Join(' ', Enumerable.Repeat("aa", AttackWordCount));
    var watch = Stopwatch.StartNew();
    try
    {
      corrector.Correct(text, new AutocorrectOptions(mode));
    }
    catch (Exception)
    {
      // A validation error is an allowed bound when it lands before the joins.
    }
    watch.Stop();
    if (watch.ElapsedMilliseconds < MaxAttackMs) return "";
    return $"correct() spent {watch.ElapsedMilliseconds}ms on {AttackWordCount} words in {mode}.";
  }
}
