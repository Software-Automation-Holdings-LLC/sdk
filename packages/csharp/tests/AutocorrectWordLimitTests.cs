using Isa.Sdk.Zyins;
using Isa.Sdk.Zyins.Reference;
using Xunit;

namespace Isa.Sdk.Tests;

/// <summary>
/// <see cref="DefaultAutocorrector.Correct"/> joins every whitespace
/// window before the dictionary lookup. These tests pin the bound that
/// removes that cost: at most <see cref="MaxWords"/> tokens are scanned,
/// and one more token returns the caller's text with no n-gram work.
/// </summary>
public sealed class AutocorrectWordLimitTests
{
    /// <summary>Inclusive cap. 64 words is a short note, and the cubic
    /// join below it is noise. 65 words is the attack.</summary>
    private const int MaxWords = 64;

    private const int AttackWords = 1500;

    /// <summary>A bounded corrector splits and returns. The unbounded
    /// join of 2000 tokens takes well over a second.</summary>
    private static readonly TimeSpan Bound = TimeSpan.FromMilliseconds(750);

    private static readonly IReadOnlyDictionary<string, string> MatchingMap =
        new Dictionary<string, string>
        {
            ["HYPRTENSION"] = "HYPERTENSION",
            ["ZZ"] = "FIXED",
        };

    private static readonly IReadOnlyDictionary<string, string> UnmatchedMap =
        new Dictionary<string, string> { ["NOMATCH"] = "NONE" };

    [Fact]
    public void Correct_AtWordLimit_StillAppliesTheTypo()
    {
        var text = Words("hyprtension", 1) + " " + Words("ok", MaxWords - 1);
        var expected = Words("HYPERTENSION", 1) + " " + Words("OK", MaxWords - 1);
        var corrector = new DefaultAutocorrector(MatchingMap);

        Assert.Equal(expected, corrector.Correct(text));
        Assert.Equal(expected, corrector.Clone().Correct(text, new AutocorrectOptions(AutocorrectMode.Submit)));
    }

    [Theory]
    [InlineData(AutocorrectMode.Submit)]
    [InlineData(AutocorrectMode.Keyup)]
    public void Correct_OnePastWordLimit_ReturnsTheOriginalText(AutocorrectMode mode)
    {
        var text = Words("zz", MaxWords + 1);
        var corrector = IsaClient.Autocorrector.Create(MatchingMap);

        var corrected = corrector.Correct(text, new AutocorrectOptions(mode));

        Assert.Equal(text, corrected);
    }

    [Fact]
    public void Correct_OnePastWordLimit_DoesNotEmitApplied()
    {
        var applied = 0;
        var text = Words("zz", MaxWords + 1) + " ";
        var corrector = new DefaultAutocorrector(MatchingMap, onApplied: _ => applied++);

        var corrected = corrector.Correct(text, new AutocorrectOptions(AutocorrectMode.Submit));

        Assert.Equal(text, corrected);
        Assert.Equal(0, applied);
    }

    [Fact]
    public void Correct_EmptyMap_AttackSizedInput_ReturnsOriginalWithinBound()
    {
        var text = Separated("zz", AttackWords, '\t');
        var corrector = new DefaultAutocorrector(new Dictionary<string, string>());

        AssertBounded(corrector, text);
    }

    [Fact]
    public void Correct_UnmatchedMap_AttackSizedInput_ReturnsOriginalWithinBound()
    {
        var text = Separated("zz", AttackWords, '\n');
        var corrector = new DefaultAutocorrector(UnmatchedMap);

        AssertBounded(corrector, text);
    }

    [Fact]
    public void LazyCorrector_EmptySpellingDataset_AttackSizedInput_ReturnsOriginalWithinBound()
    {
        var text = Separated("zz", AttackWords, '\t');
        var lazy = new LazyTypoMapAutocorrector(new BundleCache(new StaticBundle(Bundle())));

        AssertBounded(lazy, text);
    }

    [Fact]
    public void LazyCorrector_OneSpellingRow_OnePastWordLimit_ReturnsOriginal()
    {
        var text = Words("zz", MaxWords + 1);
        var bundle = Bundle(new SpellingCorrectionRow("spl_1", "zz", "FIXED"));
        var lazy = new LazyTypoMapAutocorrector(new BundleCache(new StaticBundle(bundle)));

        Assert.Equal(text, lazy.Correct(text));
    }

    private static void AssertBounded(IAutocorrector corrector, string text)
    {
        // Warm the JIT on a short phrase so the bound measures the scan.
        corrector.Correct("ok");
        var done = Task.Run(() => corrector.Correct(text));
        var finished = done.Wait(Bound);
        if (!finished)
        {
            Assert.Fail($"Correct was still joining windows after {Bound.TotalMilliseconds:0}ms");
        }
        if (!string.Equals(done.Result, text, StringComparison.Ordinal))
        {
            Assert.Fail($"attack text was rewritten ({done.Result?.Length ?? 0} bytes)");
        }
    }

    private static string Words(string token, int count) => Separated(token, count, ' ');

    private static string Separated(string token, int count, char separator)
    {
        if (count <= 0) return string.Empty;
        return string.Join(separator, Enumerable.Repeat(token, count));
    }

    private static DatasetBundleV3 Bundle(params SpellingCorrectionRow[] rows)
    {
        return new DatasetBundleV3(
            "test",
            Empty<ConditionRow>(),
            Empty<MedicationRow>(),
            Empty<NicotineOptionRow>(),
            new DatasetEntry<SpellingCorrectionRow>("test", rows.Length, rows),
            null,
            new Dictionary<string, IReadOnlyList<ProductRef>>(),
            new Dictionary<string, long>(),
            Array.Empty<string>());
    }

    private static DatasetEntry<T> Empty<T>() => new("test", 0, Array.Empty<T>());

    private sealed class StaticBundle : IBundleResolver
    {
        private readonly DatasetBundleV3 _bundle;

        public StaticBundle(DatasetBundleV3 bundle) => _bundle = bundle;

        public Task<DatasetBundleV3> GetAsync(CancellationToken ct) => Task.FromResult(_bundle);
    }
}
