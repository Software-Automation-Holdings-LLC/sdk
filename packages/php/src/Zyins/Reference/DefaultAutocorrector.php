<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins\Reference;

/**
 * Default autocorrector — line-for-line port of
 * `src/sah-ui/Input/TextField/useAutocorrect.js` in bpp2.0.
 *
 * Algorithm:
 *  1. Tokenize input on whitespace; uppercase. Input of more than 64
 *     words returns verbatim.
 *  2. For window size 1..wordCount, slide every contiguous n-gram of
 *     input words.
 *  3. For each n-gram, lookup in `typoMap`. An n-gram longer than the
 *     longest key cannot match, so it is never joined.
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
     * The window scan is quadratic in word count. Picker input is a short
     * phrase; anything longer is not text a typo map should rewrite.
     */
    private const MAX_WORDS = 64;

    private readonly int $longestKey;

    /**
     * Optional callback fired on every successful correction; receives
     * an event payload describing the swap. `null` by default.
     *
     * @var (\Closure(AutocorrectEvent):void)|null
     */
    private readonly ?\Closure $onApplied;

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
        $this->longestKey = self::longestKey($typoMap);
    }

    /**
     * Text of more than 64 words is returned verbatim and `onApplied`
     * does not fire.
     */
    public function correct(string $text, string $mode = AutocorrectorInterface::MODE_SUBMIT): string
    {
        if ($text === '' || $this->typoMap === []) {
            return $text;
        }
        $basedOnKeyup = $mode === AutocorrectorInterface::MODE_KEYUP;

        $trailingWhitespace = str_ends_with($text, ' ') ? ' ' : '';
        $upper = strtoupper($text);
        $words = preg_split('/\s+/', $upper, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        /** @var list<string> $words */
        $words = array_values($words);
        $wordCount = count($words);
        if ($wordCount > self::MAX_WORDS) {
            return $text;
        }
        $starts = self::wordStarts($words);

        $newArr = array_fill(0, $wordCount, null);
        /** @var array<int,true> $addedIndices */
        $addedIndices = [];

        for ($numWords = 0; $numWords < $wordCount; $numWords++) {
            for ($i = 0; $i < $wordCount; $i++) {
                // A window longer than every key cannot match; skip it unjoined.
                $end = min($i + $numWords + 1, $wordCount);
                if ($starts[$end] - $starts[$i] - 1 > $this->longestKey) {
                    continue;
                }
                $toAdd = array_slice($words, $i, $numWords + 1);
                $word = implode(' ', $toAdd);
                if (! isset($this->typoMap[$word])) {
                    continue;
                }
                $correction = $this->typoMap[$word];
                $shouldCorrect = $basedOnKeyup
                    ? ! (str_contains(strtoupper($correction), $word) && strlen($correction) > strlen($word))
                    : ! str_contains($upper, $correction);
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
     * @param array<array-key,string> $typoMap
     */
    private static function longestKey(array $typoMap): int
    {
        $longest = 0;
        foreach (array_keys($typoMap) as $key) {
            $longest = max($longest, strlen((string) $key));
        }
        return $longest;
    }

    /**
     * Offset of each word in `implode(' ', $words)`, plus one entry past
     * the end, so the window [$i, $end) joins to
     * `$starts[$end] - $starts[$i] - 1` bytes.
     *
     * @param list<string> $words
     * @return list<int>
     */
    private static function wordStarts(array $words): array
    {
        $starts = [0];
        $offset = 0;
        foreach ($words as $word) {
            $offset += strlen($word) + 1;
            $starts[] = $offset;
        }
        return $starts;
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
