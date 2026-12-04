/**
 * Default autocorrector. Implements the n-gram sliding-window algorithm
 * from the bpp2.0 picker hook.
 *
 * Single-threaded, synchronous, dependency-free. Safe to share across
 * concurrent calls — the instance holds no mutable per-call state.
 *
 * @example
 * ```ts
 * const corrector = new DefaultAutocorrector({
 *   typoMap: new Map([['HYPRTENSION', 'HYPERTENSION']]),
 *   versionTag: '2026.05.29',
 *   onApplied: (e) => analytics.track('autocorrect', e),
 * });
 *
 * corrector.correct('hyprtension', { mode: 'submit' });
 * // → 'HYPERTENSION'
 *
 * // Replace the typo map without losing the listener:
 * const next = corrector.clone({ typoMap: freshMap, versionTag: '2026.06.01' });
 * ```
 */
export class DefaultAutocorrector {
    typoMap;
    widestKey;
    _versionTag;
    _onApplied;
    constructor(opts) {
        this.typoMap = opts.typoMap;
        this.widestKey = widestKey(opts.typoMap);
        this._versionTag = opts.versionTag;
        this._onApplied = opts.onApplied;
    }
    /** Opaque tag tracking the version of the typo map this corrector binds. */
    get versionTag() {
        return this._versionTag;
    }
    /**
     * Apply typo corrections.
     *
     * Mirrors the bpp2.0 algorithm:
     *   1. Uppercase the input; tokenize on whitespace.
     *   2. For window size 1..wordCount, slide every contiguous n-gram.
     *      Windows wider than the widest key are never formed: they cannot
     *      match, and forming them is cubic in the word count.
     *   3. Look up the n-gram in `typoMap`. Apply guard for the mode.
     *   4. Replace the matched span; mark positions consumed.
     *   5. Fill non-matched positions with the original (uppercased) word.
     *   6. Reassemble with single-space separator; preserve trailing space.
     */
    correct(text, options) {
        if (!text)
            return text;
        const trailingWhitespace = text.endsWith(" ") ? " " : "";
        const upper = text.toUpperCase();
        // Match PHP's PREG_SPLIT_NO_EMPTY / Python's str.split() — drop empty
        // tokens that .split(/\s+/) emits at string boundaries. Otherwise a
        // trailing space produces an empty trailing token that survives all
        // the way to the join and concatenates with `trailingWhitespace` to
        // emit a double space (cross-language SDK contract requires single).
        const words = upper.split(/\s+/).filter((w) => w !== "");
        if (words.length === 0)
            return text;
        if (this.typoMap.size === 0)
            return words.join(" ") + trailingWhitespace;
        const result = Array.from({ length: words.length });
        const consumed = new Set();
        // Settled on the first submit-mode check, for every correction the input
        // can reach at once: searching the input per correction is quadratic
        // when it holds thousands of typos.
        let presentCorrections;
        let changed = false;
        // Process larger phrases first while keeping each pass to its exact
        // n-gram size; shorter tail slices are handled by later passes.
        const widestWindow = Math.min(words.length, this.widestKey);
        for (let windowSize = widestWindow - 1; windowSize >= 0; windowSize--) {
            for (let i = 0; i < words.length; i++) {
                const ngram = words.slice(i, i + windowSize + 1);
                if (ngram.length !== windowSize + 1)
                    continue;
                const key = ngram.join(" ");
                const correction = this.typoMap.get(key);
                if (correction === undefined)
                    continue;
                const correctionUpper = correction.toUpperCase();
                let shouldCorrect;
                if (options.mode === "keyup") {
                    shouldCorrect = !(correctionUpper.includes(key) && correctionUpper.length > key.length);
                }
                else {
                    presentCorrections ??= presentPhrases(words, this.reachableCorrections(words));
                    shouldCorrect = !presentCorrections.has(toPhrase(correctionUpper));
                }
                if (!shouldCorrect)
                    continue;
                if (result[i] !== undefined)
                    continue;
                if (windowOverlapsConsumed(consumed, i, ngram.length))
                    continue;
                changed = true;
                result[i] = correction;
                const windowLen = ngram.length;
                for (let n = 0; n < windowLen; n++) {
                    const consumedIndex = i + n;
                    if (consumedIndex >= words.length)
                        continue;
                    consumed.add(consumedIndex);
                    if (n > 0)
                        result[consumedIndex] = undefined;
                }
            }
        }
        for (let i = 0; i < words.length; i++) {
            if (result[i] === undefined && !consumed.has(i)) {
                result[i] = words[i];
            }
        }
        // Filter out the undefineds (positions that were absorbed into a
        // multi-word correction at a lower index) before joining.
        const joined = result.filter((x) => x !== undefined).join(" ") + trailingWhitespace;
        if (changed && this._onApplied !== undefined) {
            this._onApplied({ input: text, output: joined, mode: options.mode });
        }
        return joined;
    }
    /** Every correction, uppercased, whose key equals some window of `words`. */
    reachableCorrections(words) {
        const reachable = new Set();
        const widestWindow = Math.min(words.length, this.widestKey);
        for (let width = 1; width <= widestWindow; width++) {
            for (let start = 0; start + width <= words.length; start++) {
                const correction = this.typoMap.get(words.slice(start, start + width).join(" "));
                if (correction !== undefined)
                    reachable.add(correction.toUpperCase());
            }
        }
        return reachable;
    }
    /**
     * Return a new corrector with selected fields overridden. Useful for
     * swapping the typo map after a fresh dataset bundle arrives without
     * losing the `onApplied` sink.
     *
     * @example
     * ```ts
     * const fresh = corrector.clone({ typoMap: nextMap, versionTag: '2026.06.01' });
     * ```
     */
    clone(overrides = {}) {
        const nextVersionTag = overrides.versionTag ?? this._versionTag;
        const nextOnApplied = overrides.onApplied ?? this._onApplied;
        return new DefaultAutocorrector({
            typoMap: overrides.typoMap ?? this.typoMap,
            ...(nextVersionTag !== undefined && { versionTag: nextVersionTag }),
            ...(nextOnApplied !== undefined && { onApplied: nextOnApplied }),
        });
    }
}
/**
 * Word count of the widest key. A window of n whitespace-free words joined
 * by single spaces holds exactly n - 1 spaces, so no wider window can match.
 */
function widestKey(typoMap) {
    let widest = 0;
    for (const key of typoMap.keys()) {
        widest = Math.max(widest, key.split(" ").length);
    }
    return widest;
}
/** `text` as whitespace-tokenized words joined by single spaces. */
function toPhrase(text) {
    return text.split(/\s+/).filter((w) => w !== "").join(" ");
}
/**
 * Which `phrases` occur in `words` as consecutive token runs — never as a
 * substring inside a single token. Results are keyed by {@link toPhrase}.
 * Each phrase width costs one pass over `words`, however many phrases
 * share it.
 */
function presentPhrases(words, phrases) {
    const wanted = new Map();
    for (const raw of phrases) {
        const phrase = toPhrase(raw);
        if (phrase === "")
            continue;
        const width = phrase.split(" ").length;
        const candidates = wanted.get(width) ?? new Set();
        candidates.add(phrase);
        wanted.set(width, candidates);
    }
    const present = new Set();
    for (const [width, candidates] of wanted) {
        for (let start = 0; start + width <= words.length; start++) {
            const run = words.slice(start, start + width).join(" ");
            if (candidates.has(run))
                present.add(run);
        }
    }
    return present;
}
function windowOverlapsConsumed(consumed, start, length) {
    for (let offset = 0; offset < length; offset++) {
        if (consumed.has(start + offset))
            return true;
    }
    return false;
}
//# sourceMappingURL=Autocorrector.js.map