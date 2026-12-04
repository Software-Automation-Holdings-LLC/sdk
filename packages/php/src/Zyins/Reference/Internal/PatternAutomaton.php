<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins\Reference\Internal;

/**
 * Aho–Corasick automaton over bytes. Backs the submit-mode guard of
 * {@see \Isa\Sdk\Zyins\Reference\DefaultAutocorrector}, which must know
 * which corrections a text already contains without searching the text once
 * per correction.
 *
 * @internal
 */
final class PatternAutomaton
{
    /**
     * Which of `$patterns` occur in `$text` as substrings, decided by one
     * Aho–Corasick pass over `$text`: linear in the text plus the total
     * pattern length, however many patterns there are.
     *
     * @param list<string> $patterns
     * @return array<string,true>
     */
    public static function presentSubstrings(string $text, array $patterns): array
    {
        /** @var list<array<string,int>> $next */
        $next = [[]];
        /** @var list<int> $fail */
        $fail = [0];
        /** @var list<list<string>> $ends */
        $ends = [[]];
        foreach ($patterns as $pattern) {
            $at = 0;
            for ($i = 0, $length = strlen($pattern); $i < $length; $i++) {
                if (! isset($next[$at][$pattern[$i]])) {
                    $next[$at][$pattern[$i]] = count($next);
                    $next[] = [];
                    $fail[] = 0;
                    $ends[] = [];
                }
                $at = $next[$at][$pattern[$i]];
            }
            $ends[$at][] = $pattern;
        }

        // Each node falls back to the node for the longest proper suffix of
        // its path, linked breadth first so parents link before children.
        // Depth-one nodes keep the root.
        $queue = array_values($next[0]);
        for ($head = 0; $head < count($queue); $head++) {
            $parent = $queue[$head];
            foreach ($next[$parent] as $byte => $child) {
                $fail[$child] = self::step($next, $fail, $fail[$parent], (string) $byte);
                $queue[] = $child;
            }
        }

        $present = [];
        $reported = [];
        self::report(0, $fail, $ends, $reported, $present);
        $state = 0;
        for ($i = 0, $length = strlen($text); $i < $length; $i++) {
            $state = self::step($next, $fail, $state, $text[$i]);
            self::report($state, $fail, $ends, $reported, $present);
        }
        return $present;
    }

    /**
     * @param list<array<string,int>> $next
     * @param list<int> $fail
     */
    private static function step(array $next, array $fail, int $state, string $byte): int
    {
        while (! isset($next[$state][$byte])) {
            if ($state === 0) {
                return 0;
            }
            $state = $fail[$state];
        }
        return $next[$state][$byte];
    }

    /**
     * Mark every pattern ending at `$state`. Reporting a node reports its
     * whole failure chain, so no chain is walked twice.
     *
     * @param list<int> $fail
     * @param list<list<string>> $ends
     * @param array<int,true> $reported
     * @param array<string,true> $present
     */
    private static function report(int $state, array $fail, array $ends, array &$reported, array &$present): void
    {
        while (! isset($reported[$state])) {
            $reported[$state] = true;
            foreach ($ends[$state] as $pattern) {
                $present[$pattern] = true;
            }
            if ($state === 0) {
                return;
            }
            $state = $fail[$state];
        }
    }

    private function __construct()
    {
    }
}
