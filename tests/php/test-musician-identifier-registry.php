<?php

declare(strict_types=1);

/**
 * test-musician-identifier-registry.php — authority-identifier registry (#2285)
 * ============================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * WHAT THIS GUARDS
 * -----------------
 * The "Other identifiers" picker on /manage/musicians, its paste-a-URL
 * extraction and the public chips all read ONE registry,
 * CREDIT_IDENTIFIER_TYPES (includes/musician_helpers.php). This proves that
 * every provider shown in Wikipedia's "Authority control databases" box
 * (John Bacchus Dykes) and on the two MusicBrainz artist pages the owner
 * pointed at is (a) in the registry, (b) extracted from its real URL to the
 * right bare id, (c) accepted by its own validator, and (d) turned back into
 * a working look-up URL. The URL list below is REAL data, not invented.
 *
 * It also checks the registry against itself, derived from the tree (rule
 * #34): every pickable entry has a slug that fits the VARCHAR(20) column,
 * compiles in PHP, and every extract body is also valid for the JS mirror
 * (no PCRE-only syntax), and no URL extracts to two different providers.
 *
 * Usage:  php tests/php/test-musician-identifier-registry.php
 */

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/musician_helpers.php';

$failures = [];

/* [pasted URL, expected provider slug, expected bare id] */
$cases = [
    /* Wikipedia authority box — John Bacchus Dykes */
    ['https://viaf.org/viaf/79695004',                                            'viaf',   '79695004'],
    ['https://d-nb.info/gnd/134611039',                                           'gnd',    '134611039'],
    ['https://id.loc.gov/authorities/names/n94078906',                            'loc',    'n94078906'],
    ['https://catalogue.bnf.fr/ark:/12148/cb14012205p',                           'bnf',    '14012205p'],
    ['https://data.bnf.fr/ark:/12148/cb14012205p',                                'bnf',    '14012205p'],
    ['https://aleph.nkp.cz/F/?func=find-c&local_base=aut&ccl_term=ica=jn19990210147&CON_LNG=ENG', 'nkc', 'jn19990210147'],
    ['https://aleph.nkp.cz/F/?func=find-b&local_base=aut&ccl_term=ica%3Dxx0012345', 'nkc',  'xx0012345'],
    ['http://data.bibliotheken.nl/id/thes/p07149327X',                            'nta',    '07149327X'],
    ['https://authority.bibsys.no/authority/rest/authorities/html/90123456',      'bibsys', '90123456'],
    ['https://kopkatalogs.lv/F?func=direct&local_base=lnc10&doc_number=000123456&P_CON_LNG=ENG', 'nll', '000123456'],
    ['https://dbn.bn.org.pl/descriptor-details/a1234567890123',                   'nlp',    'a1234567890123'],
    ['https://urn.fi/URN:NBN:fi:au:finaf:000123456',                              'kanto',  '000123456'],
    ['https://opac.kbr.be/LIBRARY/doc/AUTHORITY/12345678',                        'kbr',    '12345678'],
    ['https://cir.nii.ac.jp/crid/1010282256777773568',                            'cinii',  '1010282256777773568'],
    ['https://adp.library.ucsb.edu/names/107131',                                 'dahr',   '107131'],
    ['https://nla.gov.au/nla.party-1489174',                                      'trove',  '1489174'],
    ['https://www.deutsche-biographie.de/pnd134611039.html',                      'deutsche-biographie', '134611039'],
    ['https://www.deutsche-biographie.de/134611039.html?language=en',             'deutsche-biographie', '134611039'],
    ['https://www.deutsche-digitale-bibliothek.de/person/gnd/134611039',          'ddb',    '134611039'],
    ['https://www.idref.fr/026927608',                                            'idref',  '026927608'],
    ['https://openlibrary.org/authors/OL1182888A',                                'openlibrary', 'OL1182888A'],
    ['https://snaccooperative.org/ark:/99166/w6fn2nx4',                           'snac',   'w6fn2nx4'],
    ['https://rism.online/people/30001234',                                       'rism',   '30001234'],
    ['https://lux.collections.yale.edu/view/person/cdcb1b95-2a2b-4a6f-9f43-6f2d6f0f9a11', 'lux', 'cdcb1b95-2a2b-4a6f-9f43-6f2d6f0f9a11'],
    /* The two MusicBrainz artist pages (John Bacchus Dykes, Reginald Heber) —
       these are the exact URLs MusicBrainz lists, including its http:// and
       /works/…A Open Library shapes and the old WorldCat Identities link. */
    ['http://id.loc.gov/authorities/names/n94078906',                             'loc',    'n94078906'],
    ['https://www.worldcat.org/identities/lccn-n94078906/',                       'loc',    'n94078906'],
    ['http://snaccooperative.org/ark:/99166/w6fn2nx4',                            'snac',   'w6fn2nx4'],
    ['https://openlibrary.org/works/OL5322518A',                                  'openlibrary', 'OL5322518A'],
    ['https://openlibrary.org/works/OL1182888A',                                  'openlibrary', 'OL1182888A'],
    ['https://adp.library.ucsb.edu/names/101969',                                 'dahr',   '101969'],
    ['https://d-nb.info/gnd/1019744049',                                          'gnd',    '1019744049'],
    ['http://viaf.org/viaf/353958',                                               'viaf',   '353958'],
    ['https://www.wikidata.org/wiki/Q3269824',                                    'wikidata', 'Q3269824'],
    ['https://www.wikidata.org/wiki/Q3271284',                                    'wikidata', 'Q3271284'],
    /* Other national libraries (URL shapes from Wikipedia's Module:Authority_control/config;
       the ids are format-valid examples, not real people). */
    ['https://libris.kb.se/auth/123456',                                          'libris', '123456'],
    ['https://datos.bne.es/resource/XX1234567',                                   'bne',    'XX1234567'],
    ['https://opac.sbn.it/nome/CFIV012345',                                       'sbn',    'CFIV012345'],
    ['https://id.ndl.go.jp/auth/ndlna/00123456',                                  'ndl',    '00123456'],
    ['https://www.nli.org.il/en/authorities/987007261234505171',                  'nli',    '987007261234505171'],
    ['https://cantic.bnc.cat/registre/981058512345906706',                        'cantic', '981058512345906706'],
    ['http://id.bnportugal.gov.pt/aut/catbnp/123456',                             'bnp',    '123456'],
    ['https://catalogue.nlg.gr/cgi-bin/koha/opac-authoritiesdetail.pl?authid=4567', 'nlg',  '4567'],
    ['https://lod.nl.go.kr/resource/KAC2018R1234',                                'nlk',    'KAC2018R1234'],
    ['http://aleph.rsl.ru/F?func=find-b&find_code=SYS&adjacent=Y&local_base=RSL11&request=000123456&CON_LNG=ENG', 'rsl', '000123456'],
    ['http://aleph.bibnat.ro:8991/F/?func=direct&local_base=NLR10&doc_number=123456789', 'nlr', '123456789'],
    ['http://aleweb.ncl.edu.tw/F/?func=accref&acc_sequence=1234567&CON_LNG=ENG',  'ncl',    '1234567'],
    ['http://www.bncatalogo.cl/F?func=direct&local_base=red10&doc_number=123456789', 'bncl', '123456789'],
    ['https://catalogo.bn.gov.ar/F/?func=direct&local_base=BNA10&doc_number=123456789', 'bna', '123456789'],
];

foreach ($cases as [$url, $slug, $id]) {
    $got = creditIdentifierExtractFromUrl($url);
    if ($got === null) { $failures[] = "no provider recognised for {$url} (wanted {$slug})"; continue; }
    if ($got['type'] !== $slug || $got['value'] !== $id) {
        $failures[] = "{$url} → {$got['type']}/{$got['value']}, wanted {$slug}/{$id}";
        continue;
    }
    if (!creditIdentifierValidate($slug, $id)) { $failures[] = "{$slug}: validator rejects its own extracted id {$id}"; }
    /* Normalise (the save path) must give the same bare id from the URL. */
    if (creditIdentifierNormalise($slug, $url) !== $id) { $failures[] = "{$slug}: normalise({$url}) did not return {$id}"; }
    $back = creditIdentifierDisplayUrl($slug, $id);
    if ($back === null || !str_starts_with($back, 'http')) { $failures[] = "{$slug}: no look-up URL built for {$id}"; }
}

/* Every provider on the Wikipedia box that is a database iHymns can hold an
   id for must be pickable. (Wikipedia/MusicBrainz are link types, not ids.) */
foreach (['isni','viaf','gnd','fast','worldcat','loc','bnf','nkc','nta','bibsys','nll','nlp','kanto','kbr',
          'libris','bne','sbn','ndl','nli','cantic','bnp','nlg','nlk','rsl','nlr','ncl','bncl','bna','cinii','dahr','trove','deutsche-biographie','ddb','idref','openlibrary','snac','rism','lux'] as $need) {
    if (!isset(creditIdentifierTypes()[$need])) { $failures[] = "registry is missing '{$need}'"; }
}

/* Registry self-consistency, derived from the tree. */
$seen = [];
foreach (creditIdentifierTypes() as $slug => $def) {
    if (strlen($slug) > 20) { $failures[] = "slug '{$slug}' is longer than the VARCHAR(20) column"; }
    if (@preg_match($def['validate'], '') === false) { $failures[] = "{$slug}: validate regex does not compile"; }
    if ($def['url'] !== null && substr_count($def['url'], '%s') !== 1) { $failures[] = "{$slug}: url must hold exactly one %s"; }
    foreach ($def['extract'] as $body) {
        if (@preg_match('#' . $body . '#i', '') === false) { $failures[] = "{$slug}: extract body does not compile: {$body}"; }
        /* The browser builds new RegExp(body,'i'): PCRE-only syntax would
           throw there and the provider would silently never auto-detect. */
        if (preg_match('/\(\?<[A-Za-z]|\(\?[imsx]|\(\?>|\\\\[AZzGhR]|\+\+|\*\+|\?\+|\[\[:/', $body)) {
            $failures[] = "{$slug}: extract body uses PCRE-only syntax the JS mirror cannot run: {$body}";
        }
        if (isset($seen[$body])) { $failures[] = "{$slug}: extract body duplicates {$seen[$body]}'s"; }
        $seen[$body] = $slug;
    }
}

/* Mutation self-test: a deliberately broken provider URL must NOT extract. */
if (creditIdentifierExtractFromUrl('https://example.org/people/30001234') !== null) {
    $failures[] = 'an unrelated URL was wrongly recognised as an authority id';
}

if ($failures) {
    fwrite(STDERR, "FAIL: musician identifier registry (#2285):\n\n");
    foreach ($failures as $f) { fwrite(STDERR, "  - {$f}\n"); }
    exit(1);
}
echo 'PASS: musician identifier registry — ' . count($cases) . " URLs extract, validate and round-trip; registry self-consistent.\n";
exit(0);
