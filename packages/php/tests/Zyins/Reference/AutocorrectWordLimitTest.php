<?php

declare(strict_types=1);

namespace Isa\Sdk\Tests\Zyins\Reference;

use Isa\Sdk\Zyins\Reference\AutocorrectorInterface;
use Isa\Sdk\Zyins\Reference\DefaultAutocorrector;
use PHPUnit\Framework\TestCase;

/**
 * DefaultAutocorrector joins every whitespace window before the map
 * lookup. At most 64 tokens are scanned. One more token comes back
 * unchanged, and a long run must not spend its time in those joins.
 */
final class AutocorrectWordLimitTest extends TestCase
{
    private const MAX_WORDS = 64;

    private const ATTACK_WORDS = 1500;

    private const BOUND_SECONDS = 0.75;

    public function testAtWordLimitStillAppliesTheTypo(): void
    {
        $ac = new DefaultAutocorrector(typoMap: ['HYPRTENSION' => 'HYPERTENSION']);
        $text = $this->words('hyprtension', 1) . ' ' . $this->words('ok', self::MAX_WORDS - 1);
        $expected = $this->words('HYPERTENSION', 1) . ' ' . $this->words('OK', self::MAX_WORDS - 1);

        self::assertSame($expected, $ac->correct($text, AutocorrectorInterface::MODE_SUBMIT));
        self::assertSame(
            $expected,
            $ac->clone()->correct($text, AutocorrectorInterface::MODE_SUBMIT),
        );
    }

    public function testOnePastWordLimitReturnsTheOriginalText(): void
    {
        $ac = new DefaultAutocorrector(typoMap: ['ZZ' => 'FIXED']);
        $text = $this->words('zz', self::MAX_WORDS + 1);

        foreach ([AutocorrectorInterface::MODE_SUBMIT, AutocorrectorInterface::MODE_KEYUP] as $mode) {
            self::assertSame($text, $ac->correct($text, $mode));
        }
    }

    public function testOnePastWordLimitDoesNotEmitApplied(): void
    {
        $applied = 0;
        $ac = new DefaultAutocorrector(
            typoMap: ['ZZ' => 'FIXED'],
            onApplied: static function () use (&$applied): void {
                $applied++;
            },
        );
        $text = $this->words('zz', self::MAX_WORDS + 1) . ' ';

        self::assertSame($text, $ac->correct($text, AutocorrectorInterface::MODE_SUBMIT));
        self::assertSame(0, $applied);
    }

    public function testUnmatchedMapAttackSizedInputReturnsOriginalWithinBound(): void
    {
        $ac = new DefaultAutocorrector(typoMap: ['NOMATCH' => 'NONE']);
        $text = implode("\t", array_fill(0, self::ATTACK_WORDS, 'zz'));
        $ac->correct('ok');

        $started = microtime(true);
        $got = $ac->correct($text, AutocorrectorInterface::MODE_SUBMIT);
        $elapsed = microtime(true) - $started;

        self::assertTrue(
            $got === $text && $elapsed < self::BOUND_SECONDS,
            sprintf(
                'attack text rewritten=%s elapsed_ms=%d',
                $got === $text ? 'false' : 'true',
                (int) round($elapsed * 1000),
            ),
        );
    }

    private function words(string $token, int $count): string
    {
        return implode(' ', array_fill(0, $count, $token));
    }
}
