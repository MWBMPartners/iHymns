<?php

declare(strict_types=1);

/**
 * song_similarity.php — shared song duplicate/counterpart scoring (#1215 / #1216)
 * ============================================================================
 *
 * ONE scorer for "are these two songs the same hymn?", used by:
 *   - the batch suggestion builder (includes/tools/build-song-link-suggestions.php),
 *   - the Duplicate & Counterpart review page (manage/duplicate-songs.php),
 *   - (future) the editor's inline "Suggested counterparts" panel.
 *
 * Before this module the builder carried its own private `_bsls_*` copies of
 * the maths; extracting them here is the CLAUDE.md modularity rule (one shared
 * implementation, no divergent forks).
 *
 * TWO normalisers, deliberately distinct — do not conflate them:
 *   - ihymns_normalize_title()  (includes/title_normalize.php) — the EXACT dedup
 *     fold used for grouping + the stored tblSongs.NormalizedTitle column +
 *     the ingest resolver. Accent-fold → lowercase → strip punctuation. Keeps
 *     leading articles so "A" and "The" titles don't collide.
 *   - ihymns_sim_normalise()    (HERE) — the FUZZY-COMPARE fold. Same folding
 *     PLUS leading-article stripping, because for similarity scoring "The Church's
 *     One Foundation" and "Church's One Foundation" should compare as near-equal.
 *
 * Scoring blend (unchanged from #808): 0.50·title + 0.35·first-line-lyrics +
 * 0.15·author-overlap. A shared hard identifier (ISWC / CCLI / ISRC) overrides
 * the blend to a certain match — those codes identify the composition/recording
 * by definition (#1066 identity model).
 *
 * Framework-free (no $_SERVER / session reads) so it is safe to require from the
 * public API, the editor, the CLI builder, and any /manage page.
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php';

if (!function_exists('ihymns_sim_fold')) {
    /**
     * The common fold shared by every normaliser in this file: lowercase,
     * strip diacritics, strip punctuation, collapse whitespace. Deliberately
     * does NOT strip a leading article — that is ihymns_sim_normalise()'s
     * job, layered on top, because the NAME-similarity normaliser
     * (ihymns_sim_name_normalise(), #1785) must NOT strip one: a person
     * surname particle like "La Trobe" would otherwise lose "La" and
     * collide with unrelated "Trobe" names.
     *
     * ELI5: squash any piece of text down to its bare lowercase words so
     * small spelling/typography differences don't stop two near-identical
     * strings from matching — and, since #1908, a non-Latin script (CJK,
     * Cyrillic, Greek, Thai, …) survives the squash instead of vanishing.
     *
     * DETAILED / WHY extracted (#1785 rule #22): before this, the fold
     * logic lived only inside ihymns_sim_normalise() (title fold, which
     * also strips a leading article). The musician-name similarity work
     * needs the SAME accent/punctuation/whitespace fold WITHOUT the
     * article-strip, so rather than copy the four preg_replace lines a
     * second time (the exact kind of fork rule #22 exists to prevent),
     * this splits the fold out and re-expresses ihymns_sim_normalise() as
     * article-strip(ihymns_sim_fold($s)) below — byte-identical output,
     * proved by tests/php/test-song-similarity.php passing unchanged.
     *
     * #1908 — WHY THE DIACRITIC STEP CHANGED: this used to be a bare
     * `iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s)`, the same
     * locale-dependent, script-destructive mechanism `title_normalize.php`
     * carried before its own #1908 fix (glibc TRANSLIT turns an
     * untransliterable script into a run of literal '?' characters, e.g.
     * "耶稣爱我" → "????", which the punctuation strip below then erased
     * to '' — every non-Latin title scored 0.0 against everything,
     * including itself). The fix mirrors `ihymns_normalize_title()`
     * exactly (rule #22's "shared diacritic-strip step" — the two folds
     * stay distinct functions, but this ONE step is now identical
     * machinery in both): `Normalizer::FORM_KD` (ext-intl / ICU) when
     * available, deterministic and non-destructive; the iconv fallback
     * only on an intl-absent host, ACCEPTED only when it minted no NEW '?'
     * (the D2 guard — see `ihymns_normalize_title()`'s doc-block for the
     * full mechanism). `IHYMNS_FOLD_SPECIAL` (title_normalize.php) then
     * folds the 10 letters NFKD can't decompose on its own (ł, ø, ß, …) —
     * ONE shared map, required in rather than re-declared here.
     *
     * WHAT STAYS DISTINCT FROM ihymns_normalize_title() (rule #22 —
     * do NOT merge these): after the diacritic strip, THIS fold turns
     * stripped punctuation into a SPACE (`[^\p{L}\p{N}\s] → ' '`), not a
     * deletion — "Church's" → "church s" (see
     * tests/php/test-song-similarity.php's normalise assertions), because
     * a fuzzy Levenshtein/token comparison wants "Church's" and
     * "Churchs one foundation" to still share tokens. The exact dedup fold
     * DELETES punctuation instead, because it is a strict equality key.
     *
     * @see https://www.php.net/manual/en/normalizer.normalize.php
     * @see https://www.php.net/manual/en/function.iconv.php  (ASCII//TRANSLIT fallback)
     * @see ihymns_normalize_title()  includes/title_normalize.php — the sibling
     *      exact-dedup fold sharing this diacritic-strip shape + IHYMNS_FOLD_SPECIAL
     */
    function ihymns_sim_fold(string $s): string
    {
        // Lowercase first (mb-aware) so downstream regexes + compares are case-insensitive.
        $s = mb_strtolower($s, 'UTF-8');
        if (class_exists('Normalizer')) {
            /* Deterministic, locale-independent (ext-intl / ICU) — see the
               #1908 doc-block note above for why this replaced bare iconv. */
            $n = \Normalizer::normalize($s, \Normalizer::FORM_KD);
            if (is_string($n)) {
                $s = $n;
            }
            $s = (string)preg_replace('/\p{M}+/u', '', $s);
        } else {
            /* intl-absent fallback: best-effort iconv, ACCEPTED only when it
               minted no NEW '?' — glibc TRANSLIT substitutes '?' per
               untransliterable char ("耶稣爱我" → "????"), which the
               punctuation-to-space step below would otherwise turn into a
               run of spaces instead of preserving the script. */
            $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($folded) && $folded !== ''
                && substr_count($folded, '?') === substr_count($s, '?')) {
                $s = $folded;
            }
        }
        // Fold the 10 letters NFKD leaves alone (ł, ø, ß, …) — shared map,
        // see IHYMNS_FOLD_SPECIAL's own doc-block (title_normalize.php).
        $s = strtr($s, IHYMNS_FOLD_SPECIAL);
        // Keep only letters / numbers / whitespace; everything else → space.
        // UNTOUCHED by #1908 — this SPACE (not delete) is load-bearing, see
        // the doc-block above ("church's" → "church s").
        $s = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $s) ?? $s;
        // Collapse runs of whitespace to a single space.
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }
}

if (!function_exists('ihymns_sim_normalise')) {
    /**
     * Fuzzy-compare normalisation: ihymns_sim_fold() PLUS dropping a
     * leading article — correct for TITLES ("The Church's One Foundation"
     * vs "Church's One Foundation" should compare as near-equal) but wrong
     * for PERSON NAMES (see ihymns_sim_name_normalise() below, which
     * shares the fold but skips this step).
     *
     * ELI5: squash a title down to its bare words so small spelling/wording
     * differences don't stop two versions of the same hymn from matching.
     */
    function ihymns_sim_normalise(string $s): string
    {
        $s = ihymns_sim_fold($s);
        // Drop a single leading article (English + a few common Romance/German
        // forms) — "the/a/an/o/el/la/le/les/der/die/das". Fold already
        // collapsed whitespace to single spaces, so the trailing \s+ in this
        // pattern always matches exactly one space when the article fires.
        $s = preg_replace('/^(the|a|an|o|el|la|le|les|der|die|das)\s+/u', '', $s) ?? $s;
        return trim($s);
    }
}

if (!function_exists('ihymns_sim_text')) {
    /**
     * Normalised Levenshtein similarity: 1 - levenshtein(a,b) / max(|a|,|b|).
     *
     * ELI5: 1.0 = identical strings, 0.0 = completely different. We measure how
     * many single-character edits turn one into the other, scaled by length.
     *
     * PHP's levenshtein() caps at 255 BYTES (not characters), so longer
     * inputs (a long opening verse used as the first-line signal) are
     * truncated to keep it defined.
     *
     * #1908 — WHY mb_strcut(), NOT mb_substr(): `mb_substr($a, 0, 255)`
     * caps at 255 CHARACTERS, which was harmless while every non-Latin
     * script folded to '' upstream (ihymns_sim_fold() erased it before it
     * ever reached here) — but now that CJK/Thai/… text survives the fold,
     * 255 multi-byte characters can run to 500-765+ BYTES, blowing straight
     * through levenshtein()'s 255-byte ceiling. Past that ceiling
     * levenshtein() returns -1 (not a real edit distance), which the old
     * code fed straight into `1.0 - (-1 / $max)` — a similarity ABOVE 1.0,
     * silently corrupting the composite score / confidence tier for any
     * long non-Latin pair. `mb_strcut()` caps at 255 BYTES directly (and,
     * per its own contract, never splits a multi-byte character in half —
     * it backs off to the nearest whole-character boundary), so the
     * truncated string handed to levenshtein() can never exceed the limit
     * that produces -1 in the first place. The `$d < 0` guard below is the
     * second, independent layer: even if some other future caller manages
     * to hand levenshtein() an over-length pair, the corrupt-negative
     * distance is caught and mapped to "completely different" (0.0)
     * instead of silently propagating as "more than identical".
     *
     * @see https://www.php.net/manual/en/function.levenshtein.php
     * @see https://www.php.net/manual/en/function.mb-strcut.php
     */
    function ihymns_sim_text(string $a, string $b): float
    {
        if ($a === '' && $b === '') {
            return 0.0;
        }
        // BYTE cap (not char cap) at a UTF-8 character boundary — see the
        // #1908 doc-block note above for why mb_substr() is wrong here.
        $a = mb_strcut($a, 0, 255);
        $b = mb_strcut($b, 0, 255);
        $max = max(strlen($a), strlen($b));
        if ($max === 0) {
            return 0.0;
        }
        $d = levenshtein($a, $b);
        if ($d < 0) {
            // levenshtein() signals "input too long" with -1, not a real
            // distance (#1908). Treat as "nothing in common" rather than
            // let `1.0 - (-1/$max)` mint a similarity > 1.0.
            return 0.0;
        }
        return 1.0 - ($d / $max);
    }
}

if (!function_exists('ihymns_sim_authors_jaccard')) {
    /**
     * Jaccard overlap on the lowercase token set of two pipe-joined author
     * strings (writers + composers). |A ∩ B| / |A ∪ B|.
     *
     * ELI5: of all the writer/composer names across both songs, what fraction
     * appear on BOTH? Shared authors nudge the score up; disjoint authors don't.
     *
     * @see https://en.wikipedia.org/wiki/Jaccard_index
     */
    function ihymns_sim_authors_jaccard(string $a, string $b): float
    {
        $tokA = array_filter(array_map('trim', explode('|', mb_strtolower($a, 'UTF-8'))));
        $tokB = array_filter(array_map('trim', explode('|', mb_strtolower($b, 'UTF-8'))));
        if (!$tokA && !$tokB) {
            return 0.0;
        }
        $setA = array_flip($tokA);
        $setB = array_flip($tokB);
        $inter = count(array_intersect_key($setA, $setB));
        $union = count($setA) + count($setB) - $inter;
        return $union > 0 ? ($inter / $union) : 0.0;
    }
}

/* =========================================================================
 * NAME similarity (#1785) — a PERSON-name sibling of the title/lyrics
 * scoring above, added for the musicians registry-duplicate detector
 * (/manage/musician-duplicates, plan §4.1). Built ON the existing
 * primitives (ihymns_sim_fold(), ihymns_sim_text(),
 * ihymns_sim_authors_jaccard()) rather than a fresh set — this is what
 * rule #22 means by "extend the ONE scorer, never re-fork the maths".
 * The private fork this replaces was manage/musicians-bulk-promote.php's
 * _musBulkNormalise()/_musBulkTokens()/_musBulkSimilarity() (deleted in
 * the very next commit of the #1785 sequence) — it even said in its own
 * doc-comment "mirrors the scoring shape from
 * build-song-link-suggestions.php", i.e. it already knew it was a fork.
 * ========================================================================= */

if (!function_exists('ihymns_sim_name_normalise')) {
    /**
     * PERSON-NAME fold: ihymns_sim_fold() ALONE — no leading-article strip.
     *
     * ELI5: same accent/punctuation/whitespace squash the title scorer uses,
     * but a person's name never has its first word treated as "the/a/an" —
     * that would wrongly eat the "La" off a surname particle like "La Trobe"
     * and make it collide with an unrelated "Trobe".
     *
     * DETAILED / WHY a separate function instead of just calling
     * ihymns_sim_fold() at each name call site: naming the musician-specific
     * entry point ihymns_sim_name_normalise() documents INTENT at the call
     * site (this is the person-name fold, not the title fold) and gives
     * musicianNameVariantClass() (includes/musician_helpers.php, #1785) one
     * stable symbol to depend on even if the shared fold's internals change
     * later.
     */
    function ihymns_sim_name_normalise(string $name): string
    {
        return ihymns_sim_fold($name);
    }
}

if (!function_exists('ihymns_sim_name_tokens')) {
    /**
     * Whitespace-split the folded name into its word tokens, dropping any
     * empty entries a run of punctuation-turned-spaces might otherwise
     * leave behind.
     *
     * ELI5: "John Newton" → ["john", "newton"] — used to compare two names
     * as BAGS of words rather than as one long string, which is what makes
     * "Newton, John" and "John Newton" score highly despite the comma and
     * word order.
     *
     * @return list<string>
     */
    function ihymns_sim_name_tokens(string $name): array
    {
        $folded = ihymns_sim_name_normalise($name);
        if ($folded === '') {
            return [];
        }
        return array_values(array_filter(explode(' ', $folded), static fn(string $t): bool => $t !== ''));
    }
}

if (!function_exists('ihymns_sim_name_score')) {
    /**
     * Score a candidate PERSON-NAME pair in [0, 1]. Re-expresses the maths
     * that used to live privately in manage/musicians-bulk-promote.php's
     * _musBulkSimilarity() through the shared primitives: fold-equal names
     * score 1.0 outright; otherwise a 0.6·token-Jaccard + 0.4·edit-distance
     * blend (the bulk-promote weights, kept unchanged so its existing 0.85
     * default threshold still means roughly the same thing after the
     * switch — #1785 C3).
     *
     * ELI5: "how likely are these two typed names the same person?" — a
     * blend of "do they share the same words, in any order" (token overlap)
     * and "how many single-character edits turn one into the other" (edit
     * distance), because either signal alone is fooled by a common case:
     * word-overlap alone can't tell "John Newton" from "Newton John Smith"
     * as well as this blend does, and edit-distance alone scores
     * "Newton, John" vs "John Newton" low despite them being the same name
     * because of the comma + reordering.
     *
     * DETAILED / two documented behaviour deltas vs the fork this replaces
     * (#1785 C3 commit body expands on these with real before/after
     * numbers): (1) diacritics now fold via ihymns_sim_fold()'s
     * iconv(...//TRANSLIT...) step, so "José" vs "Jose" now scores 1.0
     * (strictly better — the fork's own preg_replace-based normaliser had
     * no accent-folding step at all); (2) the >255-byte path now truncates
     * (ihymns_sim_text()'s rule, mirroring PHP's levenshtein() byte cap)
     * instead of falling back to similar_text() — unreachable in practice
     * for personal names, which never approach 255 bytes.
     *
     * @return float 0.0 (nothing alike) .. 1.0 (same name)
     */
    function ihymns_sim_name_score(string $a, string $b): float
    {
        $foldA = ihymns_sim_name_normalise($a);
        $foldB = ihymns_sim_name_normalise($b);
        if ($foldA === '' || $foldB === '') {
            return 0.0;
        }
        if ($foldA === $foldB) {
            return 1.0;
        }

        $editScore = ihymns_sim_text($foldA, $foldB);

        $tokensA = ihymns_sim_name_tokens($a);
        $tokensB = ihymns_sim_name_tokens($b);
        $tokenScore = ihymns_sim_authors_jaccard(implode('|', $tokensA), implode('|', $tokensB));

        // Token-overlap weighted higher than edit-distance — tuned (in the
        // fork this replaces) to land "J. Newton" vs "John Newton" near the
        // 0.85 default merge-review threshold.
        return (0.6 * $tokenScore) + (0.4 * $editScore);
    }
}

if (!function_exists('ihymns_sim_confidence_tier')) {
    /**
     * Map a composite score + signal onto the tblSongLinkSuggestions.Confidence
     * ENUM ('high'|'medium'|'low'). A hard-identifier signal is always 'high';
     * otherwise the fuzzy blend tiers at 0.90 / 0.80.
     *
     * ELI5: turn the raw % into a traffic-light a curator can sort by, and treat
     * an exact ISWC/CCLI/ISRC match as a green light no matter what the words say.
     */
    function ihymns_sim_confidence_tier(float $score, string $signal): string
    {
        if ($signal !== '' && $signal !== 'fuzzy') {
            // A shared hard identifier (ISWC/CCLI/ISRC) is authoritative.
            return 'high';
        }
        if ($score >= 0.90) {
            return 'high';
        }
        if ($score >= 0.80) {
            return 'medium';
        }
        return 'low';
    }
}

if (!function_exists('ihymns_sim_score')) {
    /**
     * Score a candidate pair as "same hymn?". Returns the composite + the three
     * sub-scores + the firing signal + the confidence tier.
     *
     * ELI5: compare two songs on their title, opening line and authors, blend
     * those into one %, but if they share a song/recording code just call it a
     * certain match.
     *
     * @param array $a Feature row: normTitle, normFirstLine, authors (pipe-joined),
     *                 and optional isrc / iswc / ccli (raw, '' if none).
     * @param array $b Same shape as $a.
     * @return array{score:float,title:float,lyrics:float,authors:float,signal:string,confidence:string}
     */
    function ihymns_sim_score(array $a, array $b): array
    {
        // --- Fuzzy sub-scores (always computed, so the UI can show the breakdown
        //     even when a hard ID is what clinched it). ---
        $titleScore   = ihymns_sim_text((string)($a['normTitle'] ?? ''),     (string)($b['normTitle'] ?? ''));
        $lyricsScore  = ihymns_sim_text((string)($a['normFirstLine'] ?? ''), (string)($b['normFirstLine'] ?? ''));
        $authorsScore = ihymns_sim_authors_jaccard((string)($a['authors'] ?? ''), (string)($b['authors'] ?? ''));

        $blend = (0.50 * $titleScore) + (0.35 * $lyricsScore) + (0.15 * $authorsScore);

        // --- Hard-identifier override. A shared code means the same work/recording
        //     regardless of how the words were typed. Priority ISWC > CCLI > ISRC:
        //     ISWC + CCLI identify the COMPOSITION (the song), ISRC a specific
        //     recording of it (#1066 identity model). ---
        $signal = 'fuzzy';
        $hardPairs = [
            'shared-iswc' => [trim((string)($a['iswc'] ?? '')), trim((string)($b['iswc'] ?? ''))],
            'shared-ccli' => [trim((string)($a['ccli'] ?? '')), trim((string)($b['ccli'] ?? ''))],
            'shared-isrc' => [trim((string)($a['isrc'] ?? '')), trim((string)($b['isrc'] ?? ''))],
        ];
        foreach ($hardPairs as $sig => [$va, $vb]) {
            // Both present and equal (case-insensitive) → that code is the signal.
            if ($va !== '' && strcasecmp($va, $vb) === 0) {
                $signal = $sig;
                break;
            }
        }

        $score = ($signal === 'fuzzy') ? $blend : 1.0;

        return [
            'score'      => $score,
            'title'      => $titleScore,
            'lyrics'     => $lyricsScore,
            'authors'    => $authorsScore,
            'signal'     => $signal,
            'confidence' => ihymns_sim_confidence_tier($score, $signal),
        ];
    }
}

/* =========================================================================
 * "Same words?" and "same music?" (#2441). Extends the ONE scorer (rule #22);
 * ihymns_sim_score() above is untouched. Everything here is pure: the caller
 * reads the songs. Lyrics are used to compare only, never to carry anything
 * from one song to another by line position (rule #51).
 * ========================================================================= */

if (!function_exists('ihymns_sim_words')) {
    /**
     * What the words of one song look like for comparing.
     *
     * ELI5: drop repeats (a chorus printed four times counts once), then note
     * every run of four words.
     *
     * DETAILED: lines are folded by ihymns_sim_fold() and de-duplicated. `key`
     * is a fingerprint of the distinct lines SORTED, so running order does not
     * matter; `phrases` are the 4-word sequences of the distinct lines in order.
     *
     * @link https://en.wikipedia.org/wiki/W-shingling
     *
     * @param list<string> $lines Lyric lines.
     * @return array{key:string, count:int, phrases:array<string,true>}
     */
    function ihymns_sim_words(array $lines): array
    {
        $distinct = [];
        foreach ($lines as $line) {
            $f = ihymns_sim_fold((string)$line);
            if ($f !== '') { $distinct[$f] = true; }
        }
        $distinct = array_keys($distinct);
        if ($distinct === []) {
            return ['key' => '', 'count' => 0, 'phrases' => []];
        }
        $words = explode(' ', implode(' ', $distinct));
        $phrases = [];
        for ($i = 0, $n = count($words) - 3; $i < $n; $i++) {
            $phrases[implode(' ', array_slice($words, $i, 4))] = true;
        }
        sort($distinct, SORT_STRING);
        return ['key' => md5(implode("\n", $distinct)), 'count' => count($words), 'phrases' => $phrases];
    }
}

/* The score of a pair whose ONLY supporting reason is that some of the words are
   the same, and of one that something else supports too. The Find Duplicates page
   groups only the second (duplicateSongSuggestedPairs()). */
if (!defined('SONG_SIM_WORDS_ONLY_SCORE')) {
    define('SONG_SIM_WORDS_ONLY_SCORE', 0.800);
    define('SONG_SIM_WORDS_SUPPORTED_SCORE', 0.801);
}

if (!function_exists('ihymns_sim_words_answer')) {
    /**
     * same | part | altered | different | unknown, from two ihymns_sim_words() results.
     *
     * ELI5: how much of the shorter song's wording is also in the other one?
     *
     * DETAILED: 'same' = same fingerprint, or 80% of the shorter copy's phrases
     * that are also 60% of the longer's, in either case with 30 words in each;
     * 'part' = the shorter is nearly all inside the longer but is not most of it
     * (a doxology stored on its own, against a hymn that ends with it), which
     * ihymns_sim_compare() turns into 'same' or 'altered'; 'altered' = 40% up to 80%; 'different' = 30 words
     * in each and under 20%; anything else (including no lyrics) is 'unknown'.
     */
    function ihymns_sim_words_answer(array $a, array $b): string
    {
        if ($a['count'] === 0 || $b['count'] === 0) { return 'unknown'; }
        $enough  = $a['count'] >= 30 && $b['count'] >= 30;
        /* A line or two can be the whole of two different hymns' records. */
        if ($a['key'] === $b['key']) { return $enough ? 'same' : 'unknown'; }
        $shorter = min(count($a['phrases']), count($b['phrases']));
        $common  = count(array_intersect_key($a['phrases'], $b['phrases']));
        $overlap = $shorter > 0 ? $common / $shorter : 0.0;
        if ($overlap >= 0.80) {
            if (!$enough) { return 'unknown'; }
            /* A missing or added verse still leaves most of the longer copy. */
            return $common / max(count($a['phrases']), count($b['phrases'])) >= 0.60 ? 'same' : 'part';
        }
        if ($overlap >= 0.40) { return 'altered'; }
        return ($enough && $overlap < 0.20) ? 'different' : 'unknown';
    }
}

if (!function_exists('ihymns_sim_is_placeholder_name')) {
    /**
     * Is this credit a stand-in for "nobody knows", not a person?
     *
     * ELI5: two hymns both marked "Traditional" were not written by the same
     * somebody.
     *
     * DETAILED: a name opening or closing with traditional / anonymous /
     * unknown (so "Traditional Welsh Melody" and "Author Unknown" count), or
     * one of a few whole phrases.
     */
    function ihymns_sim_is_placeholder_name(string $name): bool
    {
        $folded = ihymns_sim_name_normalise($name);
        $word = '(?:trad|traditional|traditionnel|tradicional|anon|anonymous|anonyme|anonimo|anonymus|unknown)';
        return preg_match('/^' . $word . '\b|\b' . $word . '$|^(?:public domain|various|various authors)$/', $folded) === 1;
    }
}

if (!function_exists('ihymns_sim_author_list')) {
    /**
     * The pipe-joined `authors` value ihymns_sim_score() takes, stand-ins left out,
     * so two hymns marked "Traditional" never show a shared writer.
     *
     * @param list<string> $names
     */
    function ihymns_sim_author_list(array $names): string
    {
        return implode('|', array_filter($names, static fn($n): bool => trim((string)$n) !== '' && !ihymns_sim_is_placeholder_name((string)$n)));
    }
}

if (!function_exists('ihymns_sim_same_name')) {
    /**
     * Do these two credits name the same person?
     *
     * DETAILED: ihymns_sim_name_score() 0.85 or more, or made of the same words
     * in any order ("Newton, John" is "John Newton", which the score alone puts
     * at 0.67). A stand-in ("Traditional") names nobody.
     */
    function ihymns_sim_same_name(string $x, string $y): bool
    {
        if (ihymns_sim_is_placeholder_name($x) || ihymns_sim_is_placeholder_name($y)) { return false; }
        $tx = ihymns_sim_name_tokens($x);
        $ty = ihymns_sim_name_tokens($y);
        sort($tx);
        sort($ty);
        return ($tx !== [] && $tx === $ty) || ihymns_sim_name_score($x, $y) >= 0.85;
    }
}

if (!function_exists('ihymns_sim_shared_person')) {
    /**
     * The first name the two songs have in common, or null.
     *
     * ELI5: is one of these people also on the other copy?
     *
     * DETAILED: any credit on one against any credit on the other, agreeing at
     * ihymns_sim_name_score() 0.85 or more, or made of the same words in any
     * order ("Newton, John" is "John Newton", which the score alone puts at 0.67).
     *
     * @return array{name:string, role:string}|null role is 'writer' or 'composer'.
     */
    function ihymns_sim_shared_person(array $a, array $b): ?array
    {
        foreach (['writers' => 'writer', 'composers' => 'composer'] as $list => $role) {
            foreach ((array)($a[$list] ?? []) as $x) {
                foreach (array_merge((array)($b['writers'] ?? []), (array)($b['composers'] ?? [])) as $y) {
                    if (ihymns_sim_same_name((string)$x, (string)$y)) {
                        return ['name' => (string)$x, 'role' => $role];
                    }
                }
            }
        }
        return null;
    }
}

if (!function_exists('ihymns_sim_kind')) {
    /**
     * agree | check | differ | none: where a pair of songs is shown (#2441).
     *
     * ELI5: a shared title is only a question. The words answer it; a person
     * decides. Nothing is linked or merged because of this answer.
     *
     * DETAILED: the first rule that fits wins. Different words keep two songs
     * apart unless they share a code, which makes it a question. A shared code
     * never stands in for words that could not be compared. A score is used
     * only twice: SONG_SIM_WORDS_ONLY_SCORE marks "only some words agree, nothing
     * else does", and 0.80 is today's threshold for a pair whose words cannot be
     * compared.
     *
     * @param string $words      same | altered | different | unknown | translation
     * @param bool   $identifier A shared ISWC, CCLI or ISRC.
     * @param bool   $sameTitle  The two songs share a title.
     */
    function ihymns_sim_kind(string $words, bool $identifier, bool $sameTitle, float $score): string
    {
        if ($words === 'different') { return $identifier ? 'check' : 'differ'; }
        if ($words === 'translation') { return 'check'; }
        if ($words === 'same') { return 'agree'; }
        if ($words === 'altered') { return $identifier || $score > SONG_SIM_WORDS_ONLY_SCORE ? 'agree' : 'none'; }
        if ($identifier) { return 'check'; }   /* a shared code, but the words were not compared */
        return ($sameTitle || $score >= 0.80) ? 'check' : 'none';
    }
}

if (!function_exists('ihymns_sim_compare')) {
    /**
     * Compare two songs: how likely the same hymn, and whether the words and
     * the music are each the same.
     *
     * ELI5: a shared tune does not make two hymns the same, and the same words
     * may be sung to two tunes, so the two questions get separate answers.
     *
     * DETAILED: the score is the highest rule that applies (#2441 section 3.2),
     * never below today's formula, then capped at 0.60 when the words are
     * different and no identifier is shared. Below 0.60 the confidence is
     * 'none': not a suggestion.
     *
     * @param array $a title, altTitles[], lines[], firstLine, chorusLine,
     *                 writers[], composers[], arrangers[], adaptors[], translators[],
     *                 tuneId, tuneName, iswc, ccli, isrc,
     *                 translation (true when tblSongTranslations joins the pair).
     *                 `writers` holds the words credits, `composers` the music ones.
     *                 Arrangers, adaptors and translators only explain a match;
     *                 they never change the score (#2441).
     * @param array $b Same shape.
     * @return array{score:float, confidence:string, words:string, music:string, reasons:list<string>,
     *               sameTitle:bool, identifier:bool, wordsWhy:string, people:list<array{role:string,name:string}>}
     *               `wordsWhy` says how far the words could be compared:
     *               compared, partial (one holds only part of the other),
     *               no_lyrics, too_short or unclear. `people` has one entry for
     *               each role in which both songs name the same person.
     */
    function ihymns_sim_compare(array $a, array $b): array
    {
        /* A placeholder credit says nothing about who wrote a hymn, so it is left
           out before anything is compared (a shared one then needs a real name). */
        foreach (['writers', 'composers', 'arrangers', 'adaptors', 'translators'] as $list) {
            $keep = static fn($n): bool => !ihymns_sim_is_placeholder_name((string)$n);
            $a[$list] = array_values(array_filter((array)($a[$list] ?? []), $keep));
            $b[$list] = array_values(array_filter((array)($b[$list] ?? []), $keep));
        }

        $features = static function (array $s): array {
            $lines  = array_values((array)($s['lines'] ?? []));
            $titles = [];
            foreach (array_merge([$s['title'] ?? ''], (array)($s['altTitles'] ?? [])) as $t) {
                $t = ihymns_sim_normalise((string)$t);
                if ($t !== '') { $titles[] = $t; }
            }
            $first = ihymns_sim_normalise((string)(($s['firstLine'] ?? '') ?: ($lines[0] ?? '')));
            return [
                'titles' => $titles,
                'first'  => $first,
                'chorus' => ihymns_sim_normalise((string)($s['chorusLine'] ?? '')),
                'words'  => ihymns_sim_words($lines),
                'old'    => [
                    'normTitle'     => ihymns_sim_normalise((string)($s['title'] ?? '')),
                    'normFirstLine' => $first,
                    'authors'       => implode('|', array_merge((array)($s['writers'] ?? []), (array)($s['composers'] ?? []))),
                    'iswc'          => $s['iswc'] ?? '',
                    'ccli'          => $s['ccli'] ?? '',
                    'isrc'          => $s['isrc'] ?? '',
                ],
            ];
        };
        $fa = $features($a);
        $fb = $features($b);
        $old = ihymns_sim_score($fa['old'], $fb['old']);
        $identifier = $old['signal'] !== 'fuzzy';

        $tuneA = (int)($a['tuneId'] ?? 0);
        $tuneB = (int)($b['tuneId'] ?? 0);
        $music = ($tuneA > 0 && $tuneB > 0) ? ($tuneA === $tuneB ? 'same' : 'different') : 'unknown';

        $sameTitle = array_intersect($fa['titles'], $fb['titles']) !== [];
        $wordCount = static fn(string $s): int => $s === '' ? 0 : count(explode(' ', $s));
        $sameFirst = $fa['first'] === $fb['first'] && $wordCount($fa['first']) >= 5;
        /* One copy's title is the start of the other's first line or chorus (4+ words). */
        $startsLine = static function (array $x, array $y) use ($wordCount): bool {
            foreach ($x['titles'] as $t) {
                if ($wordCount($t) < 4) { continue; }
                foreach ([$y['first'], $y['chorus']] as $line) {
                    if ($line !== '' && str_starts_with($line . ' ', $t . ' ')) { return true; }
                }
            }
            return false;
        };
        $titleIsLine = $startsLine($fa, $fb) || $startsLine($fb, $fa);

        /* One song wholly inside a much longer one is the same words only when a
           title, first line or identifier agrees; a shared writer is not enough. */
        $answer = ihymns_sim_words_answer($fa['words'], $fb['words']);
        $part = $answer === 'part';
        $agrees = $identifier || $sameTitle || $sameFirst || $titleIsLine;
        $sameWords = $part ? ($agrees ? 'same' : 'altered') : $answer;
        $translation = !empty($a['translation']) || !empty($b['translation']);
        $words = $translation ? 'translation' : $sameWords;

        $people = static fn(array $s): bool => array_merge((array)($s['writers'] ?? []), (array)($s['composers'] ?? [])) !== [];
        $comparable = $people($a) && $people($b);
        $shared = $comparable ? ihymns_sim_shared_person($a, $b) : null;
        $oneHasNoLyrics = $fa['words']['count'] === 0 || $fb['words']['count'] === 0;
        $wordsWhy = $oneHasNoLyrics ? 'no_lyrics' : ($part ? 'partial'
            : ($answer !== 'unknown' ? 'compared'
                : (min($fa['words']['count'], $fb['words']['count']) < 30 ? 'too_short' : 'unclear')));

        /* One person for each role both songs name them in. A writer on one who
           is the composer on the other is $shared, under the first song's role. */
        $found = [];
        foreach (['writers' => 'writer', 'composers' => 'composer', 'arrangers' => 'arranger', 'adaptors' => 'adaptor', 'translators' => 'translator'] as $list => $role) {
            foreach ((array)($a[$list] ?? []) as $x) {
                foreach ((array)($b[$list] ?? []) as $y) {
                    if (ihymns_sim_same_name((string)$x, (string)$y)) { $found[$role] = (string)$x; break 2; }
                }
            }
        }
        if ($shared !== null && !isset($found['writer']) && !isset($found['composer'])) { $found = [$shared['role'] => $shared['name']] + $found; }
        $foundPeople = [];
        foreach ($found as $role => $name) { $foundPeople[] = ['role' => (string)$role, 'name' => $name]; }

        $score = max(
            $old['score'],
            $identifier ? 1.0 : 0.0,
            $sameWords === 'same' ? 0.95 : 0.0,
            ($shared !== null && ($sameFirst || $titleIsLine)) ? 0.90 : 0.0,
            ($shared !== null && $sameTitle && $oneHasNoLyrics) ? 0.85 : 0.0,
            (!$comparable && $sameFirst) ? 0.82 : 0.0,
            (!$comparable && $titleIsLine) ? 0.80 : 0.0,
            $sameWords !== 'altered' ? 0.0
                : (($agrees || $translation || ($shared !== null && !$part)) ? SONG_SIM_WORDS_SUPPORTED_SCORE : SONG_SIM_WORDS_ONLY_SCORE),
            ($sameTitle && $music === 'same') ? 0.75 : 0.0,
            $sameTitle ? 0.60 : 0.0,
        );

        $reasons = [];
        if ($identifier) { $reasons[] = 'Same identifier (' . strtoupper(substr($old['signal'], 7)) . ')'; }
        if ($words === 'translation') { $reasons[] = 'One is a translation of the other'; }
        if ($sameWords === 'same') { $reasons[] = 'Same words'; }
        if ($sameWords === 'altered') { $reasons[] = 'Some of the words are the same'; }
        if ($sameTitle) { $reasons[] = 'Same title'; }
        if ($sameFirst) { $reasons[] = 'Same first line'; }
        if ($titleIsLine) { $reasons[] = 'This title is that song\'s first line'; }
        foreach ($foundPeople as $p) { $reasons[] = 'Same ' . $p['role'] . ' (' . $p['name'] . ')'; }
        if ($music === 'same') {
            $name = trim((string)(($a['tuneName'] ?? '') ?: ($b['tuneName'] ?? '')));
            $reasons[] = 'Same tune' . ($name !== '' ? ' (' . $name . ')' : '');
        }
        if ($music === 'different') { $reasons[] = 'Different tune'; }
        if ($oneHasNoLyrics) { $reasons[] = 'One copy has no lyrics, so the words could not be compared'; }
        if ($sameWords === 'different') {
            $reasons[] = $sameTitle ? 'Same title, different words' : 'Different words';
            if (!$identifier) { $score = min($score, 0.60); }
        }

        return [
            'score'      => $score,
            'confidence' => $score >= 0.60 ? ihymns_sim_confidence_tier($score, $old['signal']) : 'none',
            'words'      => $words,
            'music'      => $music,
            'reasons'    => $reasons,
            'sameTitle'  => $sameTitle,
            'identifier' => $identifier,
            'wordsWhy'   => $wordsWhy,
            'people'     => $foundPeople,
        ];
    }
}
