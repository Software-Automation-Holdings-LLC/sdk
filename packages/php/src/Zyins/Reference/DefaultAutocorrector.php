<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins\Reference;

use Isa\Sdk\Zyins\Reference\Internal\PatternAutomaton;

/**
 * Default autocorrector — line-for-line port of
 * `src/sah-ui/Input/TextField/useAutocorrect.js` in bpp2.0.
 *
 * Algorithm:
 *  1. Tokenize input on whitespace; uppercase.
 *  2. For window size 1..wordCount, slide every contiguous n-gram of
 *     input words, stopping at the widest key (wider windows cannot match).
 *  3. For each n-gram, lookup in `typoMap`.
 *  4. Skip on the typing-state guard:
 *     - {@see AutocorrectorInterface::MODE_KEYUP}: skip if
 *       `correction.includes(input) && correction.length > input.length`
 *       — protects mid-typing (`ASTHM` → `ASTHMA`).
 *     - {@see AutocorrectorInterface::MODE_SUBMIT}: skip if
 *       `input.includes(correction)` — anti-duplication
 *       (`HIGH CHOLESTEROL` → `HIGH HIGH CHOLESTEROL`).
 *  5. On match, replace `input[i..i+windowSize]` with the correction;
 *     mark positions as processed; skip ahead.
 *  6. Preserve trailing whitespace.
 *  7. Reassemble with single-space separator.
 *
 * Bound by {@see Isa::autocorrector()} or the `autocorrector`
 * constructor parameter on {@see \Isa\Sdk\Isa}.
 *
 * @example
 *  $typoMap = ['HBP' => 'HIGH BLOOD PRESSURE'];
 *  $ac = Isa::autocorrector()->create($typoMap);
 *  echo $ac->correct('hbp');                                       // "HIGH BLOOD PRESSURE"
 *  echo $ac->correct('asthm', AutocorrectorInterface::MODE_KEYUP); // "ASTHM"
 */
final class DefaultAutocorrector implements AutocorrectorInterface
{
    /**
     * Optional callback fired on every successful correction; receives
     * an event payload describing the swap. `null` by default.
     *
     * @var (\Closure(AutocorrectEvent):void)|null
     */
    private readonly ?\Closure $onApplied;

    /**
     * Word count of the widest key. A window of n whitespace-free words
     * joined by single spaces holds exactly n - 1 spaces, so no wider
     * window can match.
     */
    private readonly int $widestKey;

    /**
     * @param array<string,string> $typoMap   Map of uppercase typo → uppercase correction.
     * @param string|null          $versionTag Optional opaque tag describing the typo map (e.g. dataset version).
     * @param (\Closure(AutocorrectEvent):void)|null $onApplied
     */
    public function __construct(
        public readonly array $typoMap,
        public readonly ?string $versionTag = null,
        ?\Closure $onApplied = null,
    ) {
        $this->onApplied = $onApplied;
        $widestKey = 0;
        foreach (array_keys($typoMap) as $key) {
            $widestKey = max($widestKey, substr_count((string) $key, ' ') + 1);
        }
        $this->widestKey = $widestKey;
    }

    public function correct(string $text, string $mode = AutocorrectorInterface::MODE_SUBMIT): string
    {
        if ($text === '' || $this->typoMap === []) {
            return $text;
        }
        $basedOnKeyup = $mode === AutocorrectorInterface::MODE_KEYUP;

        $trailingWhitespace = str_ends_with($text, ' ') ? ' ' : '';
        $upper = strtoupper($text);
        $words = preg_split('/\s+/', $upper) ?: [];
        /** @var list<string> $words */
        $words = array_values($words);
        $wordCount = count($words);

        $newArr = array_fill(0, $wordCount, null);
        /** @var array<int,true> $addedIndices */
        $addedIndices = [];
        // Searching the input once per correction is quadratic when it holds
        // thousands of typos, so the first submit check settles containment
        // for every correction the input can reach, in one pass.
        /** @var array<string,true>|null $presentCorrections */
        $presentCorrections = null;

        // Forming every window up to $wordCount is cubic in the word count.
        // Past the widest key no full window can match; array_slice clamps
        // at the end, so only the short tail windows can, and they are the
        // same in every such pass. The first such pass is the last one run.
        for ($numWords = 0; $numWords < $wordCount; $numWords++) {
            $tailPass = $numWords >= $this->widestKey;
            for ($i = 0; $i < $wordCount; $i++) {
                $toAdd = array_slice($words, $i, $numWords + 1);
                $word = implode(' ', $toAdd);
                if (! isset($this->typoMap[$word])) {
                    continue;
                }
                $correction = $this->typoMap[$word];
                if (! $basedOnKeyup) {
                    $presentCorrections ??= PatternAutomaton::presentSubstrings($upper, $this->reachableCorrections($words));
                }
                $shouldCorrect = $basedOnKeyup
                    ? ! (str_contains(strtoupper($correction), $word) && strlen($correction) > strlen($word))
                    : ! isset($presentCorrections[$correction]);
                if (! $shouldCorrect) {
                    continue;
                }
                $newArr[$i] = $correction;
                for ($n = 0; $n <= $numWords; $n++) {
                    if ($i + $n < $wordCount) {
                        $addedIndices[$i + $n] = true;
                    }
                }
                if ($this->onApplied !== null) {
                    ($this->onApplied)(new AutocorrectEvent(from: $word, to: $correction, mode: $mode));
                }
                $numWords += count($toAdd) - 1;
                break;
            }
            if ($tailPass) {
                break;
            }
        }

        for ($i = 0; $i < $wordCount; $i++) {
            if ($newArr[$i] === null && ! isset($addedIndices[$i])) {
                $newArr[$i] = $words[$i];
            }
        }

        $filled = [];
        foreach ($newArr as $piece) {
            if ($piece !== null && $piece !== '') {
                $filled[] = $piece;
            }
        }
        return implode(' ', $filled) . $trailingWhitespace;
    }

    /**
     * Every correction whose key equals some window of `$words`, without repeats.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private function reachableCorrections(array $words): array
    {
        $reachable = [];
        $widestWindow = min(count($words), $this->widestKey);
        for ($width = 1; $width <= $widestWindow; $width++) {
            for ($i = 0; $i + $width <= count($words); $i++) {
                $window = implode(' ', array_slice($words, $i, $width));
                if (isset($this->typoMap[$window])) {
                    $reachable[$this->typoMap[$window]] = true;
                }
            }
        }
        return array_map('strval', array_keys($reachable));
    }

    /**
     * Return a new instance with selected fields overridden. Mirrors the
     * `clone()` extension surface in the sibling SDKs.
     *
     * @param array<string,string>|null $typoMap
     * @param (\Closure(AutocorrectEvent):void)|null $onApplied
     */
    public function clone(
        ?array $typoMap = null,
        ?string $versionTag = null,
        ?\Closure $onApplied = null,
    ): self {
        return new self(
            typoMap: $typoMap ?? $this->typoMap,
            versionTag: $versionTag ?? $this->versionTag,
            onApplied: $onApplied ?? $this->onApplied,
        );
    }
}
