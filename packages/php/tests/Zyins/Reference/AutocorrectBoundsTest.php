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
 * Spec for the cubic n-gram join in autocorrect.
 *
 * These tests fail until word count, input length, and n-gram width are
 * capped before every span is sliced and joined. Past a cap, normalized
 * text or a validation error is acceptable. A multi-word catalog key must
 * still correct.
 */
final class AutocorrectBoundsTest extends TestCase
{
    private const ATTACK_WORD_COUNT = 1600;

    private const MAX_ATTACK_MS = 400;

    private const PHRASE_TYPO = 'HIGH BLOOD PRESURE';

    private const PHRASE_FIX = 'HIGH BLOOD PRESSURE';

    private const WORD_TYPO = 'HYPRTENSION';

    private const WORD_FIX = 'HYPERTENSION';

    public function testBundleBoundCorrectStaysBoundedAfterTheSpellingTableLoads(): void
    {
        $cache = new ReferenceBundleCache();
        $cache->setBundle(new DatasetBundleV3(
            version: 'bounds',
            medications: [],
            conditions: [],
            products: [],
            nicotineOptions: [],
            spellingCorrections: [
                new SpellingCorrectionRow(id: 'spl', from: self::PHRASE_TYPO, to: self::PHRASE_FIX),
            ],
            datasets: [],
        ));
        $corrector = new BundleBoundAutocorrector($cache);

        self::assertSame(
            self::PHRASE_FIX,
            $corrector->correct('high blood presure', AutocorrectorInterface::MODE_SUBMIT),
        );
        $this->assertBounded($corrector, AutocorrectorInterface::MODE_SUBMIT);
    }

    public function testKernelCreateCorrectStaysBoundedInKeyupMode(): void
    {
        $corrector = Isa::autocorrector()->create([self::WORD_TYPO => self::WORD_FIX]);

        self::assertSame(
            self::WORD_FIX,
            $corrector->correct('hyprtension', AutocorrectorInterface::MODE_KEYUP),
        );
        self::assertSame(
            self::WORD_FIX,
            $corrector->clone()->correct('hyprtension', AutocorrectorInterface::MODE_SUBMIT),
        );
        $this->assertBounded($corrector, AutocorrectorInterface::MODE_KEYUP);
    }

    public function testDefaultAutocorrectorCorrectStaysBoundedForAOneWordKey(): void
    {
        $corrector = new DefaultAutocorrector(typoMap: [self::WORD_TYPO => self::WORD_FIX]);
        self::assertSame(
            self::WORD_FIX,
            $corrector->correct('hyprtension', AutocorrectorInterface::MODE_SUBMIT),
        );
        $this->assertBounded($corrector, AutocorrectorInterface::MODE_SUBMIT);
    }

    private function assertBounded(AutocorrectorInterface $corrector, string $mode): void
    {
        $text = implode(' ', array_fill(0, self::ATTACK_WORD_COUNT, 'aa'));
        $started = hrtime(true);
        try {
            $corrector->correct($text, $mode);
        } catch (\Throwable $err) {
            if (! $err instanceof \Exception && ! $err instanceof \Error) {
                throw $err;
            }
        }
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        self::assertLessThan(
            self::MAX_ATTACK_MS,
            $elapsedMs,
            sprintf('correct() spent %.0fms on %d words', $elapsedMs, self::ATTACK_WORD_COUNT),
        );
    }
}
