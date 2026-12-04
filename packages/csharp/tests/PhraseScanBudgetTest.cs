using System.Diagnostics;
using Isa.Sdk;
using Isa.Sdk.Zyins;
using Isa.Sdk.Zyins.Reference;
using Xunit;

namespace Isa.Sdk.Tests;

/// <summary>
/// Spelling correction must stay bounded for caller-supplied text.
/// A non-empty typo map walks every contiguous phrase. Unmatched tokens
/// never short-circuit that walk. These tests fail while the walk is
/// unbounded and pass once correction refuses over-long input or only
/// tests windows up to the longest typo-map key.
/// </summary>
public sealed class PhraseScanBudgetTest
{
    private const string UnmatchedToken = "ZZQX";
    private const int WordCount = 1500;
    private static readonly TimeSpan Budget = TimeSpan.FromMilliseconds(250);

    private static readonly Dictionary<string, string> TypoMap = new()
    {
        ["HBP"] = "HIGH BLOOD PRESSURE",
        ["HIGH BLOOD PRESSURE"] = "HYPERTENSION",
    };

    [Fact]
    public void DefaultAutocorrector_UnmatchedSubmit_ReturnsWithinBudget()
    {
        var corrector = new DefaultAutocorrector(TypoMap);
        AssertUnmatchedWithinBudget(corrector, AutocorrectMode.Submit);
    }

    [Fact]
    public void DefaultAutocorrector_UnmatchedKeyup_ReturnsWithinBudget()
    {
        var corrector = new DefaultAutocorrector(TypoMap);
        AssertUnmatchedWithinBudget(corrector, AutocorrectMode.Keyup);
    }

    [Fact]
    public void FactoryAutocorrector_UnmatchedSubmit_ReturnsWithinBudget()
    {
        var corrector = IsaClient.Autocorrector.Create(TypoMap);
        AssertUnmatchedWithinBudget(corrector, AutocorrectMode.Submit);
    }

    [Fact]
    public void LazyTypoMapAutocorrector_UnmatchedSubmit_ReturnsWithinBudget()
    {
        var corrector = new LazyTypoMapAutocorrector(new BundleCache(new FixedBundleResolver(SampleBundle())));
        AssertUnmatchedWithinBudget(corrector, AutocorrectMode.Submit);
    }

    [Fact]
    public void DefaultAutocorrector_OrdinaryPhrase_StillAppliesLongestKey()
    {
        var corrector = new DefaultAutocorrector(TypoMap);
        Assert.Equal(
            "PATIENT HAS HYPERTENSION TODAY",
            corrector.Correct("patient has high blood pressure today", new AutocorrectOptions(AutocorrectMode.Submit)));
        Assert.Equal(
            "NOTES MENTION HIGH BLOOD PRESSURE",
            corrector.Correct("notes mention hbp", new AutocorrectOptions(AutocorrectMode.Submit)));
    }

    private static void AssertUnmatchedWithinBudget(IAutocorrector corrector, AutocorrectMode mode)
    {
        var text = string.Join(' ', Enumerable.Repeat(UnmatchedToken, WordCount));
        var watch = Stopwatch.StartNew();
        var actual = corrector.Correct(text, new AutocorrectOptions(mode));
        watch.Stop();
        Assert.True(
            watch.Elapsed < Budget,
            $"Correct({mode}) took {watch.Elapsed.TotalSeconds:0.000}s for {WordCount} unmatched tokens; the phrase walk is still unbounded");
        Assert.Equal(text, actual);
    }

    private static DatasetBundleV3 SampleBundle()
    {
        return new DatasetBundleV3(
            CatalogVersion: "3.0",
            Conditions: new DatasetEntry<ConditionRow>("3.0", 0, Array.Empty<ConditionRow>()),
            Medications: new DatasetEntry<MedicationRow>("3.0", 0, Array.Empty<MedicationRow>()),
            NicotineOptions: new DatasetEntry<NicotineOptionRow>("3.0", 0, Array.Empty<NicotineOptionRow>()),
            SpellingCorrections: new DatasetEntry<SpellingCorrectionRow>(
                "3.0",
                2,
                new[]
                {
                    new SpellingCorrectionRow("spl_hbp", "HBP", "HIGH BLOOD PRESSURE"),
                    new SpellingCorrectionRow("spl_phrase", "HIGH BLOOD PRESSURE", "HYPERTENSION"),
                }),
            Etag: null,
            ProductsByFamily: new Dictionary<string, IReadOnlyList<ProductRef>>(),
            DiscontinuedProducts: new Dictionary<string, long>(),
            StateDerivatives: Array.Empty<string>());
    }

    private sealed class FixedBundleResolver : IBundleResolver
    {
        private readonly DatasetBundleV3 _bundle;

        public FixedBundleResolver(DatasetBundleV3 bundle) => _bundle = bundle;

        public Task<DatasetBundleV3> GetAsync(CancellationToken ct) => Task.FromResult(_bundle);
    }
}
