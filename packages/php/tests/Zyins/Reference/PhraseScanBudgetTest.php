<?php

declare(strict_types=1);

namespace Isa\Sdk\Tests\Zyins\Reference;

use Isa\Sdk\Isa;
use Isa\Sdk\Zyins\Reference\AutocorrectorInterface;
use Isa\Sdk\Zyins\Reference\BundleBoundAutocorrector;
use Isa\Sdk\Zyins\Reference\DatasetBundleV3;
use Isa\Sdk\Zyins\Reference\DefaultAutocorrector;
use Isa\Sdk\Zyins\Reference\ReferenceBundleCache;
use Isa\Sdk\Zyins\Reference\SpellingCorrectionRow;
use PHPUnit\Framework\TestCase;

/**
 * Spelling correction must stay bounded for caller-supplied text.
 *
 * A non-empty typo map used to build every contiguous phrase and copy
 * each one for a map lookup. Unmatched text never short-circuits that
 * walk, so a few thousand tokens holds the calling PHP worker until
 * the loops finish. These tests are the bound: they fail while that
 * walk is still unbounded, and they pass once correction either
 * refuses over-long input by returning it unchanged or only tests
 * windows up to the longest typo-map key.
 */
final class PhraseScanBudgetTest extends TestCase
{
    private const UNMATCHED_TOKEN = 'ZZQX';

    /** Longest key in the fixture map is three words. The scan must not grow with the input. */
    private const WORD_COUNT = 1500;

    private const BUDGET_SECONDS = 0.25;

    /** @var array<string,string> */
    private const TYPO_MAP = [
        'HBP' => 'HIGH BLOOD PRESSURE',
        'HIGH BLOOD PRESSURE' => 'HYPERTENSION',
    ];

    public function testDefaultAutocorrector_UnmatchedSubmit_ReturnsWithinBudget(): void
    {
        $corrector = new DefaultAutocorrector(typoMap: self::TYPO_MAP);
        $this->assertUnmatchedTextReturnsWithinBudget($corrector, AutocorrectorInterface::MODE_SUBMIT);
    }

    public function testDefaultAutocorrector_UnmatchedKeyup_ReturnsWithinBudget(): void
    {
        $corrector = new DefaultAutocorrector(typoMap: self::TYPO_MAP);
        $this->assertUnmatchedTextReturnsWithinBudget($corrector, AutocorrectorInterface::MODE_KEYUP);
    }

    public function testFactoryAutocorrector_UnmatchedSubmit_ReturnsWithinBudget(): void
    {
        $corrector = Isa::autocorrector()->create(self::TYPO_MAP);
        $this->assertUnmatchedTextReturnsWithinBudget($corrector, AutocorrectorInterface::MODE_SUBMIT);
    }

    public function testBundleBoundAutocorrector_UnmatchedSubmit_ReturnsWithinBudget(): void
    {
        $this->assertUnmatchedTextReturnsWithinBudget(
            $this->bundleBoundCorrector(),
            AutocorrectorInterface::MODE_SUBMIT,
        );
    }

    public function testBundleBoundAutocorrector_UnmatchedKeyup_ReturnsWithinBudget(): void
    {
        $this->assertUnmatchedTextReturnsWithinBudget(
            $this->bundleBoundCorrector(),
            AutocorrectorInterface::MODE_KEYUP,
        );
    }

    public function testDefaultAutocorrector_OrdinaryPhrase_StillAppliesLongestKey(): void
    {
        $corrector = new DefaultAutocorrector(typoMap: self::TYPO_MAP);
        self::assertSame(
            'PATIENT HAS HYPERTENSION TODAY',
            $corrector->correct('patient has high blood pressure today', AutocorrectorInterface::MODE_SUBMIT),
        );
        self::assertSame(
            'NOTES MENTION HIGH BLOOD PRESSURE',
            $corrector->correct('notes mention hbp', AutocorrectorInterface::MODE_SUBMIT),
        );
    }

    public function testDefaultAutocorrector_EmptyMap_ReturnsInputImmediately(): void
    {
        $corrector = new DefaultAutocorrector(typoMap: []);
        $text = $this->unmatchedText();
        $started = hrtime(true);
        $actual = $corrector->correct($text, AutocorrectorInterface::MODE_SUBMIT);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertLessThan(self::BUDGET_SECONDS, $elapsed);
        self::assertSame($text, $actual);
    }

    public function testBundleBoundAutocorrector_WithoutDataset_ReturnsInputImmediately(): void
    {
        $corrector = new BundleBoundAutocorrector(new ReferenceBundleCache());
        $text = $this->unmatchedText();
        $started = hrtime(true);
        $actual = $corrector->correct($text, AutocorrectorInterface::MODE_KEYUP);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertLessThan(self::BUDGET_SECONDS, $elapsed);
        self::assertSame($text, $actual);
    }

    private function assertUnmatchedTextReturnsWithinBudget(
        AutocorrectorInterface $corrector,
        string $mode,
    ): void {
        $text = $this->unmatchedText();
        $started = hrtime(true);
        $actual = $corrector->correct($text, $mode);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;

        self::assertLessThan(
            self::BUDGET_SECONDS,
            $elapsed,
            sprintf(
                'correct(%s) took %.3fs for %d unmatched tokens; the phrase walk is still unbounded',
                $mode,
                $elapsed,
                self::WORD_COUNT,
            ),
        );
        // A cap returns the original text. A window limit rejoins the
        // same tokens. Either result keeps every caller token.
        self::assertSame($text, $actual);
    }

    private function bundleBoundCorrector(): BundleBoundAutocorrector
    {
        $cache = new ReferenceBundleCache();
        $cache->setBundle(new DatasetBundleV3(
            version: '3.0',
            medications: [],
            conditions: [],
            products: [],
            nicotineOptions: [],
            spellingCorrections: [
                new SpellingCorrectionRow(id: 'spl_hbp', from: 'HBP', to: 'HIGH BLOOD PRESSURE'),
                new SpellingCorrectionRow(id: 'spl_phrase', from: 'HIGH BLOOD PRESSURE', to: 'HYPERTENSION'),
            ],
            datasets: [],
        ));

        return new BundleBoundAutocorrector($cache);
    }

    private function unmatchedText(): string
    {
        return implode(' ', array_fill(0, self::WORD_COUNT, self::UNMATCHED_TOKEN));
    }
}
