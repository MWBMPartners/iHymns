<?php

declare(strict_types=1);

/**
 * iHymns — split a scanned hymnal into hymns using where each word sits on the page (#1766 step 2)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the Internet Archive publishes, for each scan, every word it read AND
 * the box that word was found in (`<identifier>_djvu.xml`). With the boxes we
 * can rebuild the page as a person sees it: lines, two columns, a title in
 * capitals with its number beside it, and the specks read from music staves,
 * which we throw away. The plain text file has lost all of that.
 *
 * DETAIL: pure (a string in, an array out; no database, no network). Returns
 * the same candidate shape as `iaRecSegmentOcr()`, which stays as the fallback
 * for a book with no word-position file. The stages, in order: rows from word
 * boxes → junk rows dropped → two columns put in reading order → titles found →
 * numbers chosen as one rising run across the whole book → split syllables
 * joined. A number that does not fit the run is left blank, never guessed.
 *
 * @see https://archive.org/developers/index-apis.html
 */

/* Loaded by ia_reconcile.php only, which supplies the shared line tests and size limits. */

/** Musical markings printed in capitals that are not titles. */
const IA_LAYOUT_NOT_TITLE_RE = '/^(?:(?:semi[- ]?)?chorus|refrain|duett?|solo|quartett?e?|trio|coda|fine|interlude|amen|unison|ending|response|for male voices)\b/iu';
const IA_LAYOUT_CARRY_ON_RE  = '/\b(?:con[ce]luded|concluding|continued|continuation|cont[\'’]?d)(?=[\s\p{P}\d]*$)/iu';
const IA_LAYOUT_SKIP_PAGE_RE = '/\b(?:index|contents|preface)\b/iu';

/* The file comes from outside, so every size in it is bounded. A scanned page
   is a few thousand dots across and a word a few dozen letters. */
const IA_LAYOUT_MAX_COORD   = 20000;
const IA_LAYOUT_MAX_LETTERS = 100;
const IA_LAYOUT_MAX_CHOICES = 6; /* numbers weighed beside one title */

/* A word the scan marks below this, out of 100, is doubtful (#1766 step 3). */
const IA_LAYOUT_DOUBT_BELOW = 60;

/**
 * ELI5: is this a "…— Concluded" line of the page, not words to be sung?
 * WHY (#1766): only when it is plainly a heading — capitals or title case, the
 * marker on its own, or the hymn's own title with the marker. "kites continue
 * to rise" and "it was concluded then" are sung.
 */
function _iaLayoutIsCarryOn(string $text, string $title): bool
{
    if (preg_match(IA_LAYOUT_CARRY_ON_RE, $text) !== 1) { return false; }
    $letters = static fn(string $s): string => (string)preg_replace('/[^\p{L}]/u', '', mb_strtolower($s, 'UTF-8'));
    $rest = $letters((string)preg_replace(IA_LAYOUT_CARRY_ON_RE, ' ', $text));
    return $rest === '' || _iaRecIsAllCaps($text) || _iaRecIsTitleCase((string)preg_replace('/[,;:]/u', ' ', $text)) || ($title !== '' && $rest === $letters($title));
}

/** ELI5: "left,bottom,right,top" as four sensible numbers. @return list<int> */
function _iaLayoutBox(string $coords): array
{
    return array_map(
        static fn(string $v): int => max(0, min(IA_LAYOUT_MAX_COORD, (int)$v)),
        array_slice(explode(',', $coords), 0, 4)
    );
}

/**
 * ELI5: the whole job — word-position XML in, list of hymns out.
 *
 * @return list<array{index:int,headingNumber:?string,pageGuess:?int,rawTitle:string,firstLine:string,bodyExcerpt:string,lineStart:int,lineEnd:int}>
 *         Empty when the XML cannot be read.
 */
function iaLayoutSegment(string $xml, ?array &$dropped = null): array
{
    $dropped = null;
    [$rows, $vocab, $sure] = _iaLayoutReadRows($xml);
    if (!$rows) {
        return [];
    }
    $titles = _iaLayoutFindTitles($rows);
    $lone   = _iaLayoutFindLoneNumbers($rows);

    /* A words-only book may number its hymns with no capital title at all.
       Use the bare numbers only when they clearly outnumber the titles. */
    $loneNumbers = _iaLayoutRisingRun(array_map(static fn(int $n): array => [$n], $lone));
    if (count($loneNumbers) >= 5 && count($loneNumbers) > 2 * count($titles)) {
        $heads = [];
        foreach (array_keys($lone) as $position => $rowIndex) {
            if (isset($loneNumbers[$position])) {
                $heads[$rowIndex] = ['title' => '', 'number' => $loneNumbers[$position]];
            }
        }
    } else {
        $heads = _iaLayoutNumberTitles($rows, $titles, $lone);
    }

    $pieces = _iaLayoutAssemble($rows, $heads, $vocab, $dropped);
    /* Older scanning programs give figures that are not a percentage: nearly every
       word then falls below the mark, which would tell a person nothing. */
    if (!iaLayoutSurenessUsable($sure[0], $sure[1])) {
        foreach ($pieces as $i => $piece) {
            $pieces[$i]['doubtful'] = null;
        }
    }
    return $pieces;
}

/**
 * ELI5: are this book's "how sure" figures worth anything? Not when more than
 * half of the words that carry one fall below the doubt mark.
 */
function iaLayoutSurenessUsable(int $words, int $low): bool
{
    return $low * 2 <= $words;
}

/**
 * ELI5: the book one page at a time, with where each word sits (#1766).
 *
 * DETAILED: `page` counts every OBJECT from 1, exactly as the splitter does, so
 * a song's page number points here. `words` is [word, left, top, width, height,
 * sureness or null], positions in ten-thousandths of the page. `name` is the
 * page's own file name, which names its picture. A damaged file throws.
 *
 * @param string $path a file on disk
 * @return \Generator<int,array{page:int,name:string,text:string,words:list<array>}>
 * @link https://www.php.net/manual/en/class.xmlreader.php
 */
function iaLayoutPages(string $path): \Generator
{
    $reader = new \XMLReader();
    $before = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        /* No LIBXML_NOENT / DTDLOAD: an outside file must not be able to pull anything in. */
        if (!is_file($path) || !$reader->open($path, null, LIBXML_NONET)) {
            throw new \RuntimeException('The word-position file could not be opened.');
        }
        $page = 0;
        $width = $height = 0;
        $name = '';
        $lines = [];
        $line = [];
        $words = [];
        $box = null;
        $text = '';
        $sure = null;
        $take = static function () use (&$page, &$name, &$lines, &$line, &$words): array {
            if ($line !== []) {
                $lines[] = implode(' ', $line);
                $line = [];
            }
            return ['page' => $page, 'name' => $name, 'text' => implode("\n", $lines), 'words' => $words];
        };
        $place = static fn(int $at, int $size): int => $size > 0 ? max(0, min(10000, intdiv($at * 10000, $size))) : 0;
        while ($reader->read()) {
            $type = $reader->nodeType;
            if ($type === \XMLReader::ELEMENT) {
                if ($reader->name === 'OBJECT') {
                    if ($page > 0) {
                        yield $take();
                    }
                    $page++;
                    $width = (int)$reader->getAttribute('width');
                    $height = (int)$reader->getAttribute('height');
                    $name = '';
                    $lines = $line = $words = [];
                } elseif ($reader->name === 'PARAM' && $reader->getAttribute('name') === 'PAGE') {
                    $name = (string)$reader->getAttribute('value');
                } elseif ($reader->name === 'LINE' && $line !== []) {
                    $lines[] = implode(' ', $line);
                    $line = [];
                } elseif ($reader->name === 'WORD') {
                    $box = $reader->isEmptyElement ? null : _iaLayoutBox((string)$reader->getAttribute('coords'));
                    $text = '';
                    $sure = $reader->getAttribute('x-confidence');
                    $sure = is_numeric($sure) ? max(0, min(100, (int)round((float)$sure))) : null;
                }
            } elseif ($box !== null && ($type === \XMLReader::TEXT || $type === \XMLReader::CDATA)) {
                if (strlen($text) <= IA_LAYOUT_MAX_LETTERS * 4) {
                    $text .= $reader->value;
                }
            } elseif ($box !== null && $type === \XMLReader::END_ELEMENT && $reader->name === 'WORD') {
                $text = trim($text);
                if ($text !== '') {
                    $text = mb_substr($text, 0, IA_LAYOUT_MAX_LETTERS, 'UTF-8');
                    $line[] = $text;
                    if (count($box) === 4) {
                        /* coords are left, bottom, right, top */
                        [$left, $bottom, $right, $top] = $box;
                        $words[] = [$text, $place($left, $width), $place($top, $height),
                            $place(abs($right - $left), $width), $place(abs($bottom - $top), $height), $sure];
                    }
                }
                $box = null;
            }
        }
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new \RuntimeException('The word-position file is damaged.');
            }
        }
        if ($page > 0) {
            yield $take();
        }
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($before);
    }
}

/**
 * ELI5: read the XML one page at a time and turn it into rows of real words,
 * in the order a person would read them.
 *
 * @return array{0:list<array{text:string,h:int,page:int,raw:list<string>}>,1:array<string,true>}
 *         the rows, and every unhyphenated word the book uses. `raw` holds
 *         every word read, so that joining the rows' `raw` gives the whole book.
 */
function _iaLayoutReadRows(string $xml): array
{
    $reader = new \XMLReader();
    $before = libxml_use_internal_errors(true);
    /* No LIBXML_NOENT / DTDLOAD: an outside file must not be able to pull anything in. */
    if ($xml === '' || !$reader->XML($xml, null, LIBXML_NONET)) {
        libxml_use_internal_errors($before);
        return [[], [], [0, 0]];
    }

    $rows  = [];
    $vocab = [];
    $words = [];
    $page  = 0;
    $pending = []; /* raw lines read before the first row of real words */
    $figures = [0, 0]; /* words with a "how sure" figure, and how many of those are doubtful */
    $flush = static function () use (&$rows, &$words, &$page, &$vocab, &$pending): void {
        /* A piece beside a hyphen is a syllable, not a word of the book. */
        foreach ($words as $i => $w) {
            if ($w['skip']) { continue; }
            $bare = mb_strtolower(trim($w['t'], " \t.,;:!?\"'()“”‘’"), 'UTF-8');
            $before = $words[$i - 1]['t'] ?? '';
            $after  = $words[$i + 1]['t'] ?? '';
            if (preg_match('/^\p{L}+$/u', $bare) === 1 && !str_ends_with($before, '-') && !str_starts_with($after, '-')) {
                $vocab[$bare] = true;
            }
        }
        foreach (_iaLayoutPageRows($words) as $row) {
            if (!isset($row['text'])) {
                /* No real words here: it stays with the row it follows. */
                if ($rows) { $rows[count($rows) - 1]['raw'][] = $row['junk']; } else { $pending[] = $row['junk']; }
                continue;
            }
            $row['raw'] = array_merge($pending, [$row['raw']]);
            $pending = [];
            $rows[] = $row + ['page' => $page];
        }
        $words = [];
    };

    /* The text of a WORD is gathered as it streams past. Asking the reader for
       it whole would re-read the same letters for every word nested inside. */
    $box  = null;
    $text = '';
    $sure = null;
    libxml_clear_errors();
    while ($reader->read()) {
        $type = $reader->nodeType;
        if ($type === \XMLReader::ELEMENT) {
            if ($reader->name === 'OBJECT') {
                $flush();
                $page++;
            } elseif ($reader->name === 'WORD') {
                $box  = $reader->isEmptyElement ? null : _iaLayoutBox((string)$reader->getAttribute('coords'));
                $text = '';
                $sure = $reader->getAttribute('x-confidence');
                $sure = is_numeric($sure) ? (float)$sure : null;
            }
        } elseif ($box !== null && ($type === \XMLReader::TEXT || $type === \XMLReader::CDATA)) {
            if (strlen($text) <= IA_LAYOUT_MAX_LETTERS * 4) {
                $text .= $reader->value;
            }
        } elseif ($box !== null && $type === \XMLReader::END_ELEMENT && $reader->name === 'WORD') {
            $text = trim($text);
            if ($text !== '') {
                /* An enormous word or one with no box is kept in the raw words only. */
                $odd = count($box) !== 4 || mb_strlen($text, 'UTF-8') > IA_LAYOUT_MAX_LETTERS;
                $last = $words[count($words) - 1] ?? null;
                $words[] = (count($box) === 4
                    ? ['x0' => $box[0], 'x1' => $box[2], 'y' => ($box[1] + $box[3]) / 2, 'h' => abs($box[1] - $box[3])]
                    : ['x0' => $last['x1'] ?? 0, 'x1' => $last['x1'] ?? 0, 'y' => $last['y'] ?? 0, 'h' => $last['h'] ?? 0])
                    + ['t' => $text, 'c' => $sure, 'skip' => $odd];
                if ($sure !== null) {
                    $figures[0]++;
                    $figures[1] += $sure < IA_LAYOUT_DOUBT_BELOW ? 1 : 0;
                }
            }
            $box = null;
        }
    }
    $flush();
    $reader->close();

    /* A damaged file stops the reader part way, which looks like the end of the
       book. Treat it as no file at all, so the plain text is used instead. */
    $damaged = false;
    foreach (libxml_get_errors() as $error) {
        $damaged = $damaged || $error->level >= LIBXML_ERR_ERROR;
    }
    if ($damaged) {
        $rows = [];
        $vocab = [];
    }
    libxml_clear_errors();
    libxml_use_internal_errors($before);

    return [$rows, $vocab, $figures];
}

/** ELI5: is this one thing the scanner read a word, a number or a dash (not a speck)? */
function _iaLayoutIsWord(string $token): bool
{
    if (preg_match('/^[-—–]+$/u', $token) === 1) {
        return true;
    }
    if (preg_match('/^\p{P}*\d{2,6}\p{Lu}{2,}\p{P}*$/u', $token) === 1) {
        return true; /* a number stuck to the first word of a title */
    }
    if (preg_match('/^[\p{P}]*(\d{1,6}|\p{L}+(?:[\'’\-]\p{L}+)*)[\p{P}]*$/u', $token, $m) !== 1) {
        return false;
    }
    /* One letter on its own is nearly always a note head, except these. */
    return mb_strlen($m[1], 'UTF-8') > 1 || ctype_digit($m[1]) || in_array($m[1], ['a', 'A', 'I', 'O'], true);
}

/**
 * ELI5: which things on this row are words? A speck is not; a syllable beside a
 * hyphen ("o - ver"), "&" and words joined by punctuation ("ring;and") are.
 *
 * @param list<array{t:string}> $line in reading order
 * @return array<int,bool> one answer for each thing
 */
function _iaLayoutWordMask(array $line): array
{
    $mask = [];
    foreach ($line as $i => $w) {
        $t = $w['t'];
        $before = $line[$i - 1]['t'] ?? '';
        $after  = $line[$i + 1]['t'] ?? '';
        $mask[$i] = _iaLayoutIsWord($t) || $t === '&'
            || preg_match('/^\p{P}*\p{L}+(?:\p{P}+\p{L}+)+\p{P}*$/u', $t) === 1
            || preg_match('/^\p{Ll}-$/u', $t) === 1 && preg_match('/^\p{L}/u', $after) === 1
            || preg_match('/^-\p{Ll}$/u', $t) === 1 && preg_match('/\p{L}$/u', $before) === 1
            || preg_match('/^\p{Ll}$/u', $t) === 1 && ($before === '-' || $after === '-');
    }
    return $mask;
}

/**
 * ELI5: is a whole row real writing? Staff lines and notes come out as short
 * symbol runs, so most of a real row must be words.
 */
function _iaLayoutIsText(array $words): bool
{
    $good = 0;
    $solid = 0;
    $mask = _iaLayoutWordMask($words);
    foreach ($words as $i => $w) {
        if ($mask[$i]) {
            $good++;
            if (preg_match('/\p{L}{2}|\d{1,4}/u', $w['t']) === 1) {
                $solid++;
            }
        }
    }
    return $solid >= 1 && $good * 5 >= count($words) * 3;
}

/**
 * ELI5: one page's words → rows, with specks removed and two columns read left
 * then right. Every word also goes, untouched and in the same order, into a
 * row's `raw` line; a row with nothing but specks comes out as `junk`.
 *
 * @return list<array{text:string,h:int,doubt:?list<string>,raw:string}|array{junk:string}> `doubt` is null when the scan gives no figure
 */
function _iaLayoutPageRows(array $words): array
{
    if (!$words) {
        return [];
    }
    usort($words, static fn(array $a, array $b): int => $a['y'] <=> $b['y']);
    $lines = [];
    $current = [];
    $y = 0.0;
    foreach ($words as $w) {
        if ($current && abs($w['y'] - $y) >= max(12.0, $w['h'] * 0.6)) {
            $lines[] = $current;
            $current = [];
        }
        if (!$current) {
            $y = $w['y'];
        }
        $current[] = $w;
    }
    $lines[] = $current;

    /* Each line as all its words, and the real ones among them (same keys). */
    $kept = [];
    foreach ($lines as $i => $line) {
        usort($line, static fn(array $a, array $b): int => $a['x0'] <=> $b['x0']);
        $lines[$i] = $line;
        $usable = array_filter($line, static fn(array $w): bool => !$w['skip']);
        $kept[$i] = [];
        if ($usable && _iaLayoutIsText(array_values($usable))) {
            $mask = array_combine(array_keys($usable), _iaLayoutWordMask(array_values($usable)));
            $kept[$i] = array_filter($usable, static fn(int $k): bool => $mask[$k], ARRAY_FILTER_USE_KEY);
        }
    }

    $gutter = _iaLayoutGutter(array_values(array_map('array_values', array_filter($kept))));
    $out = [];
    $left = [];
    $right = [];
    $emit = static function (array $all, array $real) use (&$out): void {
        if (!$all) {
            return;
        }
        $rawText = static fn(array $list): string => implode(' ', array_column($list, 't'));
        if (!$real) {
            $out[] = ['junk' => $rawText($all)];
            return;
        }
        $heights = array_column($real, 'h');
        sort($heights);
        $marked = array_filter($real, static fn(array $w): bool => isset($w['c']));
        $parts = _iaLayoutSplitTitles($rawText($real));
        /* Where the line was cut in two, cut the raw words at the same word. */
        $keys = array_keys($real);
        $cuts = [0];
        $seen = 0;
        for ($p = 0; $p < count($parts) - 1; $p++) {
            $seen += count(preg_split('/\s+/u', $parts[$p], -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $cuts[] = $keys[min($seen, count($keys) - 1)];
        }
        foreach ($parts as $p => $text) {
            $doubt = null;
            if ($marked) {
                $doubt = [];
                foreach ($marked as $w) {
                    if ($w['c'] < IA_LAYOUT_DOUBT_BELOW && str_contains($text, $w['t'])) { $doubt[] = $w['t']; }
                }
            }
            $from = $cuts[$p];
            $to = $cuts[$p + 1] ?? null;
            $own = array_filter($all, static fn(int $k): bool => $k >= $from && ($to === null || $k < $to), ARRAY_FILTER_USE_KEY);
            $out[] = ['text' => $text, 'h' => $heights[intdiv(count($heights), 2)], 'doubt' => $doubt, 'raw' => $rawText($own)];
        }
    };
    $endBand = static function () use (&$left, &$right, $emit): void {
        foreach (array_merge($left, $right) as [$all, $real]) {
            $emit($all, $real);
        }
        $left = [];
        $right = [];
    };
    foreach ($lines as $i => $line) {
        if ($gutter === null) {
            $emit($line, $kept[$i]);
        } elseif ($kept[$i] && _iaLayoutCrosses(array_values($kept[$i]), $gutter)) {
            $endBand();
            $emit($line, $kept[$i]);
        } else {
            foreach ([true, false] as $isLeft) {
                $side = static fn(array $w): bool => ($w['x0'] < $gutter) === $isLeft;
                $all = array_filter($line, $side);
                if (!$all) { continue; }
                if ($isLeft) { $left[] = [$all, array_filter($kept[$i], $side)]; } else { $right[] = [$all, array_filter($kept[$i], $side)]; }
            }
        }
    }
    $endBand();
    return $out;
}

/**
 * ELI5: two hymns side by side often share one title row, "12 FIRST TITLE
 * 13 SECOND TITLE". Cut it before the second number.
 * @return list<string>
 */
function _iaLayoutSplitTitles(string $text): array
{
    return preg_split('/(?<=\p{Lu}{2}|\p{Lu}{2}\p{P})\s+(?=\p{P}*\d{2,6}\s*(?:[AIO]\s+)?\p{Lu}{2,}(?!\p{Ll}))/u', $text) ?: [$text];
}

/** ELI5: does this row run across the line down the middle of the page? */
function _iaLayoutCrosses(array $line, int $x): bool
{
    $before = null;
    foreach ($line as $w) {
        if ($w['x0'] < $x && $w['x1'] > $x) {
            return true;
        }
        if ($w['x0'] >= $x) {
            /* Words either side of x, spaced like ordinary words: one row, not two columns. */
            return $before !== null && ($w['x0'] - $before['x1']) < 1.2 * $w['h'];
        }
        $before = $w;
    }
    return false;
}

/**
 * ELI5: find an empty strip down the middle of the page, if there is one.
 * @param array<int,list<array{x0:int,x1:int,h:int}>> $lines
 */
function _iaLayoutGutter(array $lines): ?int
{
    if (count($lines) < 8) {
        return null;
    }
    $from = min(array_map(static fn(array $l): int => $l[0]['x0'], $lines));
    $to   = max(array_map(static fn(array $l): int => $l[count($l) - 1]['x1'], $lines));
    $best = null;
    $bestScore = null;
    for ($x = (int)($from + ($to - $from) * 0.38); $x <= (int)($from + ($to - $from) * 0.62); $x += 12) {
        $left = 0;
        $right = 0;
        $across = 0;
        foreach ($lines as $line) {
            if (_iaLayoutCrosses($line, $x)) {
                $across++;
                continue;
            }
            if ($line[0]['x0'] < $x) { $left++; }
            if ($line[count($line) - 1]['x0'] >= $x) { $right++; }
        }
        if ($left < 5 || $right < 5 || $across > max(2, (int)(0.15 * min($left, $right)))) {
            continue;
        }
        $score = min($left, $right) - 3 * $across;
        if ($bestScore === null || $score > $bestScore) {
            $best = $x;
            $bestScore = $score;
        }
    }
    return $best;
}

/**
 * ELI5: is this row a hymn title (words in capitals, maybe a number either
 * side)? Returns the title and the numbers seen, or null.
 *
 * @return array{title:string,numbers:list<int>}|null
 */
function _iaLayoutReadTitle(string $text): ?array
{
    $tokens = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $numbers = [];
    $take = static function (string $token) use (&$numbers): bool {
        if (preg_match('/^\p{P}*(\d{1,6})\p{P}*$/u', $token, $m) !== 1) {
            return preg_match('/^[\p{P}\p{S}]+$/u', $token) === 1;
        }
        $numbers = array_merge($numbers, _iaLayoutNumberReadings($m[1]));
        return true;
    };
    /* "12THE TITLE": the number is often stuck to the first word. */
    if ($tokens && preg_match('/^(\p{P}*\d+)(\p{Lu}.*)$/u', $tokens[0], $stuck) === 1) {
        array_splice($tokens, 0, 1, [$stuck[1], $stuck[2]]);
    }
    /* Specks before the title are short and in small letters: "hi TIS SHINING". */
    while ($tokens && ($take($tokens[0]) || preg_match('/^\p{Ll}{1,4}$/u', $tokens[0]) === 1)) { array_shift($tokens); }
    while ($tokens && $take($tokens[count($tokens) - 1])) { array_pop($tokens); }

    $title = rtrim(implode(' ', $tokens), ' .,;:-—');
    $letters = (string)preg_replace('/[^\p{L}]/u', '', $title);
    /* A bracket means a tune name, "(DUKE STREET. …", not a title. */
    if (mb_strlen($letters, 'UTF-8') < 5 || count($tokens) > 12 || str_contains($title, '(')) {
        return null;
    }
    $upper = mb_strlen((string)preg_replace('/[^\p{Lu}]/u', '', $letters), 'UTF-8');
    if ($upper / mb_strlen($letters, 'UTF-8') < 0.8 || preg_match('/\p{Lu}{3}/u', $title) !== 1
        || preg_match('/[AEIOUY]/u', $title) !== 1 || preg_match(IA_LAYOUT_NOT_TITLE_RE, $title) === 1) {
        return null;
    }
    return ['title' => $title, 'numbers' => $numbers];
}

/**
 * ELI5: the scanner sometimes glues two numbers together ("4450" = page 44,
 * hymn 50), so offer the whole and both halves; the rising run picks one.
 * @return list<int>
 */
function _iaLayoutNumberReadings(string $digits): array
{
    $readings = strlen($digits) <= 4 ? [(int)$digits] : [];
    if (strlen($digits) >= 4) {
        for ($cut = 1; $cut < strlen($digits); $cut++) {
            foreach ([substr($digits, 0, $cut), substr($digits, $cut)] as $part) {
                if ($part[0] !== '0' && strlen($part) <= 4 && strlen($part) >= 2) {
                    $readings[] = (int)$part;
                }
            }
        }
    }
    return array_values(array_filter($readings, static fn(int $n): bool => $n > 0 && $n <= 2500));
}

/**
 * ELI5: every row that is a title, leaving out running page headers,
 * "…— Concluded" second pages and index/preface pages.
 *
 * @return array<int,array{title:string,numbers:list<int>}> keyed by row index
 */
function _iaLayoutFindTitles(array $rows): array
{
    $skip = _iaLayoutSkipPages($rows);
    $heights = array_column($rows, 'h');
    sort($heights);
    $usual = $heights[intdiv(count($heights), 2)] ?? 0;

    $titles = [];
    $seen = [];
    foreach ($rows as $i => $row) {
        if (isset($skip[$row['page']]) || $row['h'] < $usual * 0.9
            || _iaLayoutIsCarryOn($row['text'], '')) {
            continue;
        }
        $read = _iaLayoutReadTitle($row['text']);
        if ($read !== null) {
            $titles[$i] = $read;
            $fold = _iaRecFoldHeaderLine($read['title']);
            $seen[$fold] = ($seen[$fold] ?? 0) + 1;
        }
    }
    $previous = null;
    foreach ($titles as $i => $read) {
        $fold = _iaRecFoldHeaderLine($read['title']);
        /* Four or more times = a page header. Twice running = a second page. */
        if ($seen[$fold] > IA_REC_HEADER_MIN_REPEATS || $fold === $previous) {
            unset($titles[$i]);
        }
        $previous = $fold;
    }
    return $titles;
}

/** ELI5: pages headed "Index", "Contents" or "Preface" hold no hymns. @return array<int,true> */
function _iaLayoutSkipPages(array $rows): array
{
    $skip = [];
    $onPage = [];
    foreach ($rows as $row) {
        $onPage[$row['page']] = ($onPage[$row['page']] ?? 0) + 1;
        if ($onPage[$row['page']] <= 3 && preg_match(IA_LAYOUT_SKIP_PAGE_RE, $row['text']) === 1
            && _iaLayoutReadTitle($row['text']) !== null) {
            $skip[$row['page']] = true;
        }
    }
    return $skip;
}

/** ELI5: rows that are nothing but a number. @return array<int,int> row index => number */
function _iaLayoutFindLoneNumbers(array $rows): array
{
    $skip = _iaLayoutSkipPages($rows);
    $lone = [];
    $edge = [];
    $count = count($rows);
    foreach ($rows as $i => $row) {
        if (isset($skip[$row['page']]) || preg_match('/^(\d{1,4})\s*\.?$/', $row['text'], $m) !== 1) {
            continue;
        }
        $lone[$i] = (int)$m[1];
        $first = $i === 0 || $rows[$i - 1]['page'] !== $row['page'];
        $last  = $i === $count - 1 || $rows[$i + 1]['page'] !== $row['page'];
        if ($first || $last) {
            $edge[$i] = (int)$m[1] - $row['page'];
        }
    }
    /* A top or bottom number that moves in step with the scan's pages is a page number. */
    $offsets = array_count_values($edge);
    foreach ($edge as $i => $offset) {
        if ($offsets[$offset] >= 5) {
            unset($lone[$i]);
        }
    }
    return $lone;
}

/**
 * ELI5: hymn numbers only go up. Out of every number seen beside every title,
 * pick the longest, tightest rising run; anything that does not fit (a page
 * number, a misread) is left out.
 *
 * @param array<int,list<int>> $choices one list of possible numbers per heading, in book order
 * @return array<int,int> heading position => chosen number
 */
function _iaLayoutRisingRun(array $choices): array
{
    $picks = [];
    /* Capped: the search below grows with the square of the list. */
    foreach (array_slice(array_values($choices), 0, IA_REC_MAX_CANDIDATES) as $position => $numbers) {
        foreach (array_slice(array_unique($numbers), 0, IA_LAYOUT_MAX_CHOICES) as $n) {
            $picks[] = [$position, $n];
        }
    }
    $score = [];
    $from = [];
    $best = null;
    foreach ($picks as $i => [$position, $n]) {
        $score[$i] = 1.0 - min($n - 1, 100) / 250;
        $from[$i] = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            [$earlier, $m] = $picks[$j];
            if ($earlier === $position || $m >= $n) {
                continue;
            }
            $with = $score[$j] + 1.0 - min($n - $m - 1, 100) / 250;
            if ($with > $score[$i]) {
                $score[$i] = $with;
                $from[$i] = $j;
            }
        }
        if ($best === null || $score[$i] > $score[$best]) {
            $best = $i;
        }
    }
    $chosen = [];
    for ($i = $best; $i !== null; $i = $from[$i]) {
        $chosen[$picks[$i][0]] = $picks[$i][1];
    }
    return $chosen;
}

/**
 * ELI5: give each title its number — from its own row, or a bare number on
 * the row just before or after it.
 *
 * @return array<int,array{title:string,number:?int}> keyed by row index
 */
function _iaLayoutNumberTitles(array $rows, array $titles, array $lone): array
{
    $choices = [];
    foreach ($titles as $i => $read) {
        $numbers = $read['numbers'];
        foreach ([$i - 1, $i + 1] as $near) {
            if (isset($lone[$near]) && $rows[$near]['page'] === $rows[$i]['page']) {
                $numbers[] = $lone[$near];
            }
        }
        $choices[] = $numbers;
    }
    $chosen = _iaLayoutRisingRun($choices);

    $heads = [];
    $position = 0;
    foreach ($titles as $i => $read) {
        $heads[$i] = ['title' => $read['title'], 'number' => $chosen[$position] ?? null];
        $position++;
    }
    /* In a numbered book, capital lines before hymn 1 are the title page and the like. */
    if (count($chosen) >= 5 && count($chosen) * 10 >= count($heads) * 3) {
        foreach ($heads as $i => $head) {
            if ($head['number'] !== null) {
                break;
            }
            unset($heads[$i]);
        }
    }
    return $heads;
}

/**
 * ELI5: put words split under the music back together — "beau - ti - ful" →
 * "beautiful" — while leaving a real pair such as "well-known" alone.
 *
 * @param array<string,true> $vocab words the book prints unhyphenated
 */
function _iaLayoutJoinSyllables(string $line, array $vocab): string
{
    /* A hyphen with a space beside it, before a small letter, is a syllable break: always join. */
    $line = (string)preg_replace('/(\p{L})(?:\s+-\s*|-\s+)(?=\p{Ll})/u', '$1', $line);
    return (string)preg_replace_callback(
        '/\p{L}+(?:-\p{L}+)+/u',
        static function (array $m) use ($vocab): string {
            $parts = explode('-', mb_strtolower($m[0], 'UTF-8'));
            $allWords = true;
            foreach ($parts as $part) {
                $allWords = $allWords && mb_strlen($part, 'UTF-8') > 2 && isset($vocab[$part]);
            }
            return $allWords && !isset($vocab[implode('', $parts)]) ? $m[0] : str_replace('-', '', $m[0]);
        },
        $line
    );
}

/**
 * ELI5: cut the rows at each heading and describe each piece.
 *
 * @param array<int,array{title:string,number:?int}> $heads keyed by row index, in book order
 */
function _iaLayoutAssemble(array $rows, array $heads, array $vocab, ?array &$dropped = null): array
{
    $skip = _iaLayoutSkipPages($rows);
    $starts = array_keys($heads);
    $out = [];
    foreach ($starts as $b => $start) {
        $end = $starts[$b + 1] ?? count($rows);
        $body = [];
        $pageEnd = $rows[$start]['page'];
        $doubtful = null;
        for ($k = $start; $k < $end; $k++) {
            if (!isset($skip[$rows[$k]['page']]) && !_iaLayoutIsCarryOn($rows[$k]['text'], $heads[$start]['title'])) {
                $body[] = _iaLayoutJoinSyllables($rows[$k]['text'], $vocab);
                $pageEnd = $rows[$k]['page'];
                if (isset($rows[$k]['doubt'])) { $doubtful = array_merge($doubtful ?? [], $rows[$k]['doubt']); }
            }
        }

        $title = $heads[$start]['title'];
        $verseOne = '';
        $plain = '';
        foreach (array_slice($body, 1) as $line) {
            $isVerseOne = preg_match('/^1\s?[.,]\s+(.+)$/u', $line, $m) === 1;
            $line = $isVerseOne ? $m[1] : $line;
            if ($title === '' && !_iaRecIsTuneLine($line) && !ctype_digit(rtrim($line, '. '))) {
                $title = rtrim($line, ' .,;:');
            }
            if (count(preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY)) < 3 || _iaRecIsAllCaps($line)) {
                continue;
            }
            if ($isVerseOne) {
                $verseOne = $line;
                break;
            }
            /* Not the epigraph, the credits or the copyright notice. */
            if ($plain === '' && !_iaRecIsAuthorLine($line) && !_iaRecIsTuneLine($line)
                && preg_match('/copyright|used by|by per|[—"“”]|\p{Lu}\.\s?\p{Lu}\./iu', $line) !== 1) {
                $plain = $line;
            }
        }

        $out[] = [
            'index'          => $b,
            'headingNumber'  => $heads[$start]['number'] !== null ? (string)$heads[$start]['number'] : null,
            'pageGuess'      => $rows[$start]['page'],
            'rawTitle'       => $title,
            'firstLine'      => $verseOne !== '' ? $verseOne : $plain,
            'bodyExcerpt'    => mb_substr(implode("\n", $body), 0, 1000, 'UTF-8'),
            'lineStart'      => $start,
            'lineEnd'        => $end,
            /* For the import inbox (#1766 step 3); everything else ignores these. */
            'bodyLines'      => $body,
            'pageEnd'        => $pageEnd,
            'doubtful'       => $doubtful,
            '_nonBlankCount' => count($body),
            '_lineCount'     => count($body),
        ];
    }
    $pieces = _iaRecApplySanityBounds($out, $dropped);
    return _iaRecGiveRawLines($pieces, array_column($rows, 'raw'), $dropped);
}
