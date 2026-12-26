<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins\Reference\Internal;

/**
 * Reports which needles occur as substrings of a text. Walks the text once
 * through an Aho–Corasick automaton over the needles, so the cost is the
 * text plus the needles, never their product — the autocorrector's submit
 * guard asks about every correction a long input raises.
 *
 * Byte-wise, matching {@see str_contains()}. Mirrors the Go
 * `presentNeedles` in `zyins/reference/present_needles.go`.
 *
 * @internal {@see \Isa\Sdk\Zyins\Reference\DefaultAutocorrector} is the
 * only caller; consumers never touch this directly.
 */
final class PresentNeedles
{
    /**
     * @param list<string> $needles
     * @return array<string,true> Every needle found in $text, as a key.
     */
    public static function in(string $text, array $needles): array
    {
        [$next, $fail, $ends] = self::automaton($needles);
        $present = [];
        /** @var array<int,true> $reported */
        $reported = [];
        $state = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $byte = $text[$i];
            while ($state !== 0 && ! isset($next[$state][$byte])) {
                $state = $fail[$state];
            }
            $state = $next[$state][$byte] ?? 0;
            // A node already reported has reported its whole fail chain too.
            for ($s = $state; $s !== 0 && ! isset($reported[$s]); $s = $fail[$s]) {
                $reported[$s] = true;
                foreach ($ends[$s] ?? [] as $needle) {
                    $present[$needle] = true;
                }
            }
        }
        foreach ($ends[0] ?? [] as $needle) {
            $present[$needle] = true;
        }
        return $present;
    }

    /**
     * Trie edges, fail links, and the needles ending at each node.
     *
     * @param list<string> $needles
     * @return array{array<int,array<string,int>>, array<int,int>, array<int,list<string>>}
     */
    private static function automaton(array $needles): array
    {
        $next = [0 => []];
        $fail = [0 => 0];
        $ends = [];
        foreach ($needles as $needle) {
            $state = 0;
            $length = strlen($needle);
            for ($i = 0; $i < $length; $i++) {
                $byte = $needle[$i];
                if (! isset($next[$state][$byte])) {
                    $child = count($next);
                    $next[$state][$byte] = $child;
                    $next[$child] = [];
                    $fail[$child] = 0;
                }
                $state = $next[$state][$byte];
            }
            $ends[$state][] = $needle;
        }

        $queue = array_values($next[0]);
        for ($head = 0; $head < count($queue); $head++) {
            $parent = $queue[$head];
            foreach ($next[$parent] as $byte => $child) {
                $state = $fail[$parent];
                while ($state !== 0 && ! isset($next[$state][$byte])) {
                    $state = $fail[$state];
                }
                $fail[$child] = $next[$state][$byte] ?? 0;
                $queue[] = $child;
            }
        }
        return [$next, $fail, $ends];
    }
}
