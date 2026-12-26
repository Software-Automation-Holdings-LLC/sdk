<?php

declare(strict_types=1);

namespace Isa\Sdk\Tests\Zyins\Reference;

use Isa\Sdk\Zyins\Reference\AutocompleteOptions;
use Isa\Sdk\Zyins\Reference\ConditionRow;
use Isa\Sdk\Zyins\Reference\ConditionsMatcher;
use Isa\Sdk\Zyins\Reference\DatasetBundleV3;
use Isa\Sdk\Zyins\Reference\DefaultAutocompleteAlgorithm;
use Isa\Sdk\Zyins\Reference\MedicationRow;
use Isa\Sdk\Zyins\Reference\MedicationsMatcher;
use Isa\Sdk\Zyins\Reference\Reference;
use Isa\Sdk\Zyins\Reference\Suggestion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Autocomplete must stay bounded when the query is a long run of words that
 * are not in the catalog. The suggestion limit is applied only after scoring,
 * and the typo fallback is on by default, so an unbounded ranker spends time
 * that grows with query words times catalog tokens. A fix rejects or ignores
 * words past a small budget before that walk. Short queries, including a
 * one-word typo, still resolve.
 *
 * These tests fail while every unmatched word is scored. They pass once that
 * work no longer grows with the extra words.
 */
#[CoversClass(DefaultAutocompleteAlgorithm::class)]
#[CoversClass(ConditionsMatcher::class)]
#[CoversClass(MedicationsMatcher::class)]
final class AutocompleteQueryBoundTest extends TestCase
{
    /** Rows in the synthetic v3 catalog. Large enough that a full fuzzy walk is visible. */
    private const CATALOG_ROWS = 300;

    /** Words a normal autocomplete query is allowed to cost. */
    private const BOUNDED_WORD_COUNT = 8;

    /** Words an attacker appends. Must not cost more than a small multiple of the bound. */
    private const UNBOUNDED_WORD_COUNT = 160;

    /** How much slower the long miss may be than the short miss, same catalog and limit. */
    private const MAX_SLOWDOWN = 4.0;

    private const SUGGESTION_LIMIT = 1;

    public function testRankDoesNotGrowWithUnmatchedQueryWords(): void
    {
        $reference = new Reference();
        $candidates = $reference->conditions->list(self::catalog());
        $algorithm = new DefaultAutocompleteAlgorithm();
        $options = new AutocompleteOptions(limit: self::SUGGESTION_LIMIT);

        self::assertMissStaysBounded(
            static fn (string $query): array => $algorithm->rank($query, $candidates, $options),
        );
    }

    public function testConditionAutocompleteDoesNotGrowWithUnmatchedQueryWords(): void
    {
        $bundle = self::catalog();
        $reference = new Reference();
        $options = new AutocompleteOptions(limit: self::SUGGESTION_LIMIT);

        self::assertMissStaysBounded(
            static fn (string $query): array => $reference->conditions->autocomplete($query, $options, $bundle),
        );
    }

    public function testMedicationAutocompleteDoesNotGrowWithUnmatchedQueryWords(): void
    {
        $bundle = self::catalog();
        $reference = new Reference();
        $options = new AutocompleteOptions(limit: self::SUGGESTION_LIMIT);

        self::assertMissStaysBounded(
            static fn (string $query): array => $reference->medications->autocomplete($query, $options, $bundle),
        );
    }

    public function testOneWordTypoStillResolvesWhenTheQueryIsInsideTheBudget(): void
    {
        $bundle = self::typoCatalog();
        $reference = new Reference();
        $suggestions = $reference->conditions->autocomplete(
            'chrons',
            new AutocompleteOptions(limit: self::SUGGESTION_LIMIT),
            $bundle,
        );

        self::assertNotEmpty($suggestions);
        self::assertSame('CROHNSDISEASE', $suggestions[0]->id());
    }

    public function testOneWordPrefixStillResolvesAgainstTheFullCatalog(): void
    {
        $bundle = self::catalog();
        $reference = new Reference();
        $suggestions = $reference->conditions->autocomplete(
            'Alphabeta0000',
            new AutocompleteOptions(limit: self::SUGGESTION_LIMIT),
            $bundle,
        );

        self::assertCount(self::SUGGESTION_LIMIT, $suggestions);
        self::assertSame('C0', $suggestions[0]->id());
    }

    /**
     * @param callable(string): list<Suggestion> $rank
     */
    private static function assertMissStaysBounded(callable $rank): void
    {
        $shortQuery = self::missQuery(self::BOUNDED_WORD_COUNT);
        $longQuery = self::missQuery(self::UNBOUNDED_WORD_COUNT);

        $rank($shortQuery);

        $shortMs = min(
            self::elapsedMilliseconds(static fn (): array => $rank($shortQuery)),
            self::elapsedMilliseconds(static fn (): array => $rank($shortQuery)),
        );
        $longResult = [];
        $longMs = self::elapsedMilliseconds(static function () use ($rank, $longQuery, &$longResult): array {
            $longResult = $rank($longQuery);

            return $longResult;
        });

        self::assertGreaterThan(0.0, $shortMs);
        self::assertLessThanOrEqual(self::SUGGESTION_LIMIT, count($longResult));
        // The additive term absorbs timer noise when a fix rejects the long
        // query before any scoring. It does not hide a walk that still
        // scales with the extra words.
        $allowanceMs = max($shortMs * self::MAX_SLOWDOWN, $shortMs + 50.0);
        self::assertLessThan(
            $allowanceMs,
            $longMs,
            sprintf(
                'A %d-word catalog miss took %.1fms after an %d-word miss took %.1fms. '
                . 'The suggestion limit is %d, so extra words must be dropped before fuzzy scoring.',
                self::UNBOUNDED_WORD_COUNT,
                $longMs,
                self::BOUNDED_WORD_COUNT,
                $shortMs,
                self::SUGGESTION_LIMIT,
            ),
        );
    }

    private static function missQuery(int $words): string
    {
        $parts = [];
        for ($i = 0; $i < $words; $i++) {
            // Ten letters, edit distance and metaphone away from the catalog tokens.
            $parts[] = 'qqzx' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . 'ww';
        }

        return implode(' ', $parts);
    }

    private static function catalog(): DatasetBundleV3
    {
        $conditions = [];
        $medications = [];
        for ($i = 0; $i < self::CATALOG_ROWS; $i++) {
            $tag = str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $conditions[] = new ConditionRow(
                id: 'C' . $i,
                name: "Alphabeta{$tag} Gammadelta{$tag} Epsilonzeta{$tag}",
            );
            $medications[] = new MedicationRow(
                id: 'M' . $i,
                name: "Hydrochloro{$tag} Levothyrox{$tag} Sertraline{$tag}",
            );
        }

        return new DatasetBundleV3(
            version: '3.0',
            medications: $medications,
            conditions: $conditions,
            products: [],
            nicotineOptions: [],
            spellingCorrections: [],
            datasets: [],
        );
    }

    private static function typoCatalog(): DatasetBundleV3
    {
        return new DatasetBundleV3(
            version: '3.0',
            medications: [],
            conditions: [
                new ConditionRow(id: 'CROHNSDISEASE', name: "Crohn's Disease"),
                new ConditionRow(id: 'DIABETES', name: 'Diabetes'),
            ],
            products: [],
            nicotineOptions: [],
            spellingCorrections: [],
            datasets: [],
        );
    }

    /**
     * @param callable(): list<Suggestion> $call
     */
    private static function elapsedMilliseconds(callable $call): float
    {
        $started = hrtime(true);
        $call();

        return (hrtime(true) - $started) / 1_000_000;
    }
}
