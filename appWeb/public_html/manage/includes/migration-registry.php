<?php

declare(strict_types=1);

/**
 * iHymns — Migration Registry (single source of truth)
 *
 * Each migration's four facets — script filename, dashboard card text, and
 * pending-probe — co-located under one slug. The legacy arrays in
 * setup-database.php ($migrationOrder, $migrationCards, $migrationProbes,
 * plus the migration entries of $scriptMap) are derived from this so
 * existing call sites continue to work unchanged.
 *
 * Adding a new migration: append one entry to the returned array. The order
 * of array keys IS the bulk-runner deployment order — keep dependencies
 * upstream of dependents. CI guards (tests/php/test-migration-registry.php
 * and tests/php/test-schema-coverage.php) verify that the registry stays
 * consistent and that schema.sql mirrors every migration-created table.
 *
 * Required helpers (defined in setup-database.php at include time):
 *   _migProbe_tableExists, _migProbe_columnExists, _migProbe_indexExists,
 *   _migProbe_columnIsNullable, _migProbe_triggerExists,
 *   _migProbe_columnDataType (#1741 P1 — ENUM/SET->VARCHAR widening probes)
 *
 * Required globals (set by setup-database.php at include time):
 *   $hasCredentials  — used by the IANA card's extra_html block
 *
 * Direct HTTP access is denied — this file only meaningful when required
 * from setup-database.php's registry-load step.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/* The FK expectations two of the probes below need (#1690).
 *
 * ELI5: the list of "which links to a song's id should exist" lives in one
 * place; the migration cards that create those links read it from there rather
 * than each keeping their own copy.
 *
 * Detail: `SONG_RELOCATE_EXPECTED_SONGID_FKS` + `songRelocateFksFixedBy()` are
 * declared in includes/song_relocate.php, which is where the songbook move
 * consumes them. Sourcing the probes from the same const is what stops a card's
 * pendency, the move's refusal and the migration's own DDL from drifting apart —
 * the exact drift that left `songid-prefix-fixup` permanently "already applied"
 * on an install whose four FKs were still RESTRICT (rule #35).
 *
 * Loading is side-effect-free: the file declares functions and constants, and
 * its own require of db_mysql.php only reads a credentials file if one exists —
 * it opens no connection. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
           . DIRECTORY_SEPARATOR . 'song_relocate.php';

/* B2 (account/profile rewrite, epic #2180): the ONE description of "old personal
   links still to blank", shared by the manual migration below and its probe so
   the two can never disagree. Declares functions and constants only. */
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes'
           . DIRECTORY_SEPARATOR . 'privacy_legacy_blank.php';

/**
 * Does a live FK constraint exist on this table, and if so is its UPDATE_RULE
 * something other than CASCADE?
 *
 * ELI5: "is this link set up so a rename follows through?" — used by the two
 * cards that create or repair such links.
 *
 * Detail: returns FALSE when the constraint is absent (that is the other
 * probe's question) and TRUE only for a constraint that is really there and
 * really not cascading. Names are BOUND, never interpolated (rule #5).
 */
function _migProbe_fkUpdateRuleNotCascade(\mysqli $db, string $table, string $constraint): bool
{
    $stmt = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME        = ?
            AND CONSTRAINT_NAME   = ?
            AND UPDATE_RULE      <> 'CASCADE'
          LIMIT 1"
    );
    $stmt->bind_param('ss', $table, $constraint);
    $stmt->execute();
    $hit = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $hit;
}

/**
 * Is a named FK constraint present in the live schema?
 *
 * ELI5: "has this link been created yet?"
 */
function _migProbe_constraintExists(\mysqli $db, string $table, string $constraint): bool
{
    $stmt = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME        = ?
            AND CONSTRAINT_NAME   = ?
          LIMIT 1"
    );
    $stmt->bind_param('ss', $table, $constraint);
    $stmt->execute();
    $hit = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $hit;
}

/**
 * A column's current COLUMN_COMMENT text, or '' when the column/comment is
 * absent. Used ONLY by the organisation-licences schema-reconcile probe
 * (#2078) to detect whether the LicenceType comment has been updated to
 * reference the tblLicenceTypes registry — none of the other probes need
 * comment text, so this stays a one-off helper rather than a column added
 * to every table's probe vocabulary.
 *
 * ELI5: "what does this column's comment say right now?"
 */
function _migProbe_columnComment(\mysqli $db, string $table, string $column): string
{
    $stmt = $db->prepare(
        'SELECT COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['COLUMN_COMMENT'] : '';
}

/**
 * A column's current DEFAULT as plain text, or null when the column does not
 * exist. Used by the 'song-language-default-und' probe (#2132).
 *
 * ELI5: "what does this column fill in when a row gives no value?"
 *
 * Detail: MariaDB (10.2.7 and later) reports a string default WITH its quotes
 * (`'en'`) while MySQL reports it bare (`en`), so the quotes are stripped here
 * and both answer `en`. A NULL default comes back as ''. Names are bound, never
 * interpolated (rule #5).
 * https://mariadb.com/kb/en/information-schema-columns-table/
 */
function _migProbe_columnDefaultValue(\mysqli $db, string $table, string $column): ?string
{
    $stmt = $db->prepare(
        'SELECT COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($row === null) {
        return null;
    }
    return trim((string)($row[0] ?? ''), "'");
}

return [
    'account-sync' => [
        'script' => 'migrate-account-sync.php',
        'card' => [
            'title'  => 'Account Sync &amp; Shared Setlists',
            'body'   => 'Adds the <code>Settings</code> column to <code>tblUsers</code>'
                      . ' (per-device prefs sync) and creates <code>tblSharedSetlists</code>,'
                      . ' then imports any legacy share-link JSON files into the new table.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Account Sync Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblUsers', 'Settings'),
    ],
    'credits' => [
        'script' => 'migrate-credit-fields.php',
        'card' => [
            'title'  => 'Credit Fields (#497)',
            'body'   => 'Adds <code>TuneName</code> and <code>Iswc</code> columns to'
                      . ' <code>tblSongs</code>, and creates'
                      . ' <code>tblSongArrangers</code>, <code>tblSongAdaptors</code>'
                      . ' and <code>tblSongTranslators</code>. Idempotent — safe to re-run.',
            'button' => 'Run Credit Fields Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongs', 'TuneName'),
    ],
    'songbook-meta' => [
        'script' => 'migrate-songbook-meta.php',
        'card' => [
            'title'  => 'Songbook Metadata (#502)',
            'body'   => 'Adds <code>Colour</code> (catch-up — missed forward-migration on older'
                      . ' databases), <code>IsOfficial</code>, <code>Publisher</code>,'
                      . ' <code>PublicationYear</code>, <code>Copyright</code> and'
                      . ' <code>Affiliation</code> columns to <code>tblSongbooks</code>,'
                      . ' and flags existing non-Misc songbooks as official.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Songbook Metadata Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'IsOfficial'),
    ],
    'user-features-catchup' => [
        'script' => 'migrate-user-features-catchup.php',
        'card' => [
            'title'  => 'User Features Catch-Up (#517)',
            'body'   => 'Catches up three pieces of user-feature schema that landed in'
                      . ' <code>schema.sql</code> without forward-migrations and were'
                      . ' surfaced by the Schema Audit page: <code>tblUserGroups.AllowCardReorder</code>,'
                      . ' <code>tblUserSetlists</code> table, and <code>tblSearchQueries</code>'
                      . ' table. Idempotent — safe to re-run.',
            'button' => 'Run User Features Catch-Up Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblUserGroups', 'AllowCardReorder'),
    ],
    'activity-log-expand' => [
        'script' => 'migrate-activity-log-expand.php',
        'card' => [
            'title'  => 'Activity Log Expansion (#535)',
            'body'   => 'Extends <code>tblActivityLog</code> with the columns required by the'
                      . ' comprehensive instrumentation pass: <code>Result</code>,'
                      . ' <code>UserAgent</code>, <code>RequestId</code>, <code>Method</code>,'
                      . ' <code>DurationMs</code>, plus indexes on <code>Result</code> and'
                      . ' <code>RequestId</code> for the common debug-query patterns.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Activity Log Expansion Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblActivityLog', 'RequestId'),
    ],
    'credit-people' => [
        'script' => 'migrate-credit-people.php',
        'card' => [
            'title'  => 'Credit People Registry (#545)',
            'body'   => 'Creates the registry tables that back the new'
                      . ' <code>/manage/credit-people</code> area: <code>tblCreditPeople</code>'
                      . ' (canonical name plus optional birth/death + notes),'
                      . ' <code>tblCreditPersonLinks</code> (multiple external reference URLs'
                      . ' per person), and <code>tblCreditPersonIPI</code> (multiple IPI Name'
                      . ' Numbers per person). The five song-credit tables are not modified —'
                      . ' this is additive. Idempotent — safe to re-run.',
            'button' => 'Run Credit People Registry Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblCreditPeople'),
    ],
    'credit-people-flags' => [
        'script' => 'migrate-credit-people-flags.php',
        'card' => [
            'title'  => 'Credit People Flags (#584, #585)',
            'body'   => 'Adds the <code>IsSpecialCase</code> and <code>IsGroup</code>'
                      . ' classification flags to <code>tblCreditPeople</code> so the registry'
                      . ' can distinguish special-case attributions (Anonymous, Traditional,'
                      . ' Public Domain, Unknown) from real individuals, and groups / bands /'
                      . ' collectives (Hillsong United, Bethel Music) from single people.'
                      . ' Backfills the four obvious special-case names on first run.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Credit People Flags Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblCreditPeople', 'IsSpecialCase'),
    ],
    'song-artists' => [
        'script' => 'migrate-song-artists.php',
        'card' => [
            'title'  => 'Songs Artist credit (#587)',
            'body'   => 'Adds <code>tblSongArtists</code> — a sixth credit role parallel to the'
                      . ' existing five (writers / composers / arrangers / adaptors /'
                      . ' translators). Captures the recording / release artist of'
                      . ' contemporary worship songs (e.g. <em>Hillsong Worship</em> for'
                      . ' "What a Beautiful Name") and feeds the future ProPresenter export.'
                      . ' Names auto-register in <code>tblCreditPeople</code> via the same'
                      . ' INSERT-IGNORE pattern as the other roles. Idempotent — safe to re-run.',
            'button' => 'Run Songs Artist Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongArtists'),
    ],
    'credit-people-slug' => [
        'script' => 'migrate-credit-people-slug.php',
        'card' => [
            'title'  => 'Credit People Slug + public page (#588)',
            'body'   => 'Adds <code>tblCreditPeople.Slug</code> with a UNIQUE index, backfills'
                      . ' it from each row\'s Name (collision-safe with numeric suffixes), and'
                      . ' unlocks the public <code>/people/&lt;slug&gt;</code> landing page —'
                      . ' bio, lifespan, external links, and a discography grouped by role'
                      . ' across the six song-credit tables. Idempotent — safe to re-run.',
            'button' => 'Run Credit People Slug Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblCreditPeople', 'Slug'),
    ],
    'credit-people-slug-rebackfill' => [
        'script' => 'migrate-credit-people-slug-rebackfill.php',
        'card' => [
            'title'  => 'Credit People Slug re-backfill (audit follow-up)',
            'body'   => 'Data-fix counterpart to the slug-on-every-insert sweep across the eight'
                      . ' <code>INSERT INTO tblCreditPeople</code> call sites. Several admin paths'
                      . ' (Add Person, Rename / Merge auto-register, the editor save_song auto-promote)'
                      . ' historically omitted <code>Slug</code> from the INSERT — the column\'s'
                      . ' <code>NOT NULL DEFAULT \'\'</code> declaration meant the first such row landed'
                      . ' with <code>Slug=\'\'</code> and every subsequent INSERT tripped the UNIQUE'
                      . ' <code>uk_Slug</code> constraint. This migration finds any registry row whose'
                      . ' <code>Slug</code> is empty / NULL and assigns a collision-safe slug computed'
                      . ' from <code>Name</code>. Idempotent — re-running only touches rows that still'
                      . ' need a slug.',
            'button' => 'Re-backfill Empty Slugs',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblCreditPeople', 'Slug')) return false;
            $res = $db->query("SELECT 1 FROM tblCreditPeople WHERE Slug = '' OR Slug IS NULL LIMIT 1");
            $needs = $res && $res->fetch_row() !== null;
            if ($res) $res->close();
            return $needs;
        },
    ],
    'credit-people-name-parts' => [
        'script' => 'migrate-credit-people-name-parts.php',
        'card' => [
            'title'  => 'Credit People Structured Name (#934)',
            'body'   => 'Adds <code>FirstNames</code>, <code>Surname</code> and <code>Suffix</code>'
                      . ' columns to <code>tblCreditPeople</code> so the registry can distinguish'
                      . ' "Cecil Frances Humphreys / Alexander" from "Charles / Wesley / Jr".'
                      . ' Backfills the three fields from each row\'s existing <code>Name</code>'
                      . ' using a heuristic that peels trailing suffixes (Jr, III, PhD…) and'
                      . ' assumes the last token is the surname. Group / special-case rows are'
                      . ' skipped — those keep <code>Name</code> as-is. Idempotent — safe to re-run;'
                      . ' a curator\'s manual edits are never overwritten on re-run.',
            'button' => 'Run Credit People Structured-Name Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblCreditPeople', 'Surname'),
    ],
    'credit-people-aliases' => [
        'script' => 'migrate-credit-people-aliases.php',
        'card' => [
            'title'  => 'Credit People AKA / Aliases',
            'body'   => 'Adds <code>tblCreditPersonAliases</code> — MusicBrainz-style alternative'
                      . ' names per credit-person. Each alias carries a Type (legal / artist /'
                      . ' pseudonym / nickname / maiden / search-hint / misspelling / other), an'
                      . ' optional IETF BCP 47 Locale for transliterations'
                      . ' ("John Doe" en ↔ "ジョン・ドウ" ja), an <code>IsPrimary</code> flag for'
                      . ' the preferred display form, plus optional <code>SortName</code> /'
                      . ' <code>Note</code>. Searched alongside the canonical <code>Name</code> in'
                      . ' admin filter, editor typeahead and site search; surfaced as JSON-LD'
                      . ' <code>alternateName</code> on the public <code>/people/&lt;slug&gt;</code>'
                      . ' page. Bulk-import auto-detects "Smith (a.k.a. Jones)" patterns. Idempotent.',
            'button' => 'Run Credit People Aliases Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblCreditPersonAliases'),
    ],
    'catalogues' => [
        'script' => 'migrate-catalogues.php',
        'card' => [
            'title'  => 'Catalogues — many-to-many song grouping (#941)',
            'body'   => 'Adds <code>tblCatalogues</code> + <code>tblCatalogueSongs</code> so songs can'
                      . ' be tagged into free-form thematic / curatorial groupings (Christmas, Modern'
                      . ' worship, Public-Domain only, denominational affiliations, …) — orthogonal to'
                      . ' the existing songbook hierarchy. One song can sit in many catalogues; admin'
                      . ' CRUD lives at <a href="/manage/catalogues">/manage/catalogues</a>.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Catalogues Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblCatalogues'),
    ],
    'backfill-works-from-iswc' => [
        'script' => 'backfill-works-from-iswc.php',
        'card' => [
            'title'  => 'Backfill Works from existing ISWCs (#942)',
            'body'   => 'Walks <code>tblSongs.Iswc</code> and creates one <code>tblWorks</code> row per'
                      . ' distinct ISWC, then links every song carrying that ISWC into <code>tblWorkSongs</code>.'
                      . ' Title for new Works is derived from the most-common Title across member songs;'
                      . ' the lowest-numbered member is flagged <code>IsCanonical=1</code>. Idempotent —'
                      . ' re-runs add only the genuinely missing memberships and never overwrite a'
                      . ' curator\'s existing Work row. External-API enrichment (ISWCnet / MusicBrainz / MRO IDs)'
                      . ' is a separate follow-up (#943).',
            'button' => 'Backfill Works from ISWCs',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblWorks')) return false;
            try {
                /* @deleted-visible: migration probe (#1694) — backfill
                   completeness is PHYSICAL; a hidden song's ISWC still needs
                   its Work row so the link is intact on restore.
                   @disabled-visible: same reasoning, one predicate over
                   (#1765) — migration probes report PHYSICAL schema/data
                   completeness regardless of a songbook's disabled state. */
                $r = $db->query(
                    "SELECT 1 FROM tblSongs s
                      WHERE s.Iswc IS NOT NULL AND TRIM(s.Iswc) <> ''
                        AND NOT EXISTS (SELECT 1 FROM tblWorks w WHERE w.Iswc = s.Iswc)
                      LIMIT 1"
                );
                $pending = $r && $r->fetch_row() !== null;
                if ($r) $r->close();
                return $pending;
            } catch (\Throwable $_e) { return false; }
        },
    ],
    'user-avatar-service' => [
        'script' => 'migrate-user-avatar-service.php',
        'card' => [
            'title'  => 'Per-user avatar service (#616)',
            'body'   => 'Adds <code>tblUsers.AvatarService</code> so each signed-in user can'
                      . ' override the project-level avatar resolver default — Gravatar,'
                      . ' Libravatar, DiceBear identicon (no third-party request), or None.'
                      . ' NULL on this column means "inherit project default", so existing'
                      . ' users behave identically until they choose to opt in or out via'
                      . ' Settings &gt; Profile &gt; Avatar source. Idempotent — safe to re-run.',
            'button' => 'Run Per-user Avatar Service Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblUsers', 'AvatarService'),
    ],
    'organisation-licences' => [
        'script' => 'migrate-organisation-licences.php',
        'card' => [
            'title'  => 'Multiple licence types per organisation (#640)',
            'body'   => 'Adds <code>tblOrganisationLicences</code> — a join table so each'
                      . ' organisation can hold any number of licences (e.g. CCLI for lyrics +'
                      . ' MRL for musical notation). Backfills one row per org from the'
                      . ' existing primary <code>LicenceType</code> column. The primary column'
                      . ' is left in place for back-compat; tier resolution unions across both.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Multi-licence Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblOrganisationLicences'),
    ],
    'organisation-licences-schema-reconcile' => [
        'script' => 'migrate-reconcile-organisation-licences-schema.php',
        'card' => [
            'title'  => 'Reconcile organisation-licences schema (#2078)',
            'body'   => 'Brings an install that already ran the'
                      . ' &ldquo;Multiple licence types per organisation (#640)&rdquo; card'
                      . ' into line with the shape a fresh install gets from'
                      . ' <code>schema.sql</code> — the two had drifted apart in ways that'
                      . ' change behaviour, not just cosmetics. The important one:'
                      . ' <code>ExpiresAt</code> was a plain date on a migrated install'
                      . ' and a full date-and-time on a fresh one, so a licence expiring'
                      . ' &ldquo;today&rdquo; answered the CCLI gate&rsquo;s expiry check'
                      . ' differently depending on which install you were on. An existing'
                      . ' date-only expiry becomes end-of-that-day once it gains a time'
                      . ' (an expiry has always meant &ldquo;valid through the end of this'
                      . ' day&rdquo;). Also renames the index/constraint that had drifted'
                      . ' apart in name only (<code>uk_OrgLicence</code> &rarr;'
                      . ' <code>uniq_OrgLicence</code>, <code>fk_OrgLicences_Org</code>'
                      . ' &rarr; <code>fk_OrgLicence_Org</code>), and narrows'
                      . ' <code>LicenceNumber</code> from 255 to 100 characters ONLY when'
                      . ' nothing currently stored is longer than that — a longer value'
                      . ' is left exactly as it is (with a message naming the row count)'
                      . ' rather than risk truncating it. Idempotent — every step re-checks'
                      . ' the live schema first, so a second run (or a run against a'
                      . ' database that is already partway there) is a clean no-op for'
                      . ' whatever has already landed. A no-op, not a fatal, when'
                      . ' <code>tblOrganisationLicences</code> doesn&rsquo;t exist yet.',
            'button' => 'Reconcile Organisation-licences Schema',
        ],
        /* Data-derived, genuinely inspects the live schema (rule #19) — pending
           (true) when the table is absent (mirrors the "organisation-licences"
           card's own probe: nothing to reconcile yet) OR when ANY of the target
           shapes isn't there yet. Some of these may stay pending forever on an
           install where the LicenceNumber-narrow was skipped for real data-
           safety reasons (see the migration's own WARN output) — that is the
           honest answer, not a bug: the table genuinely isn't fully reconciled
           until the data is trimmed and the migration re-run. Any read error
           reports pending too (fail-safe, mirrors "consolidate-org-licences"). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblOrganisationLicences')) { return true; }
            try {
                if (_migProbe_columnDataType($db, 'tblOrganisationLicences', 'LicenceNumber') !== 'varchar'
                    || _migProbe_columnCharLength($db, 'tblOrganisationLicences', 'LicenceNumber') !== 100
                    || _migProbe_columnIsNullable($db, 'tblOrganisationLicences', 'LicenceNumber')) {
                    return true;
                }
                if (_migProbe_columnDataType($db, 'tblOrganisationLicences', 'ExpiresAt') !== 'timestamp') { return true; }
                if (_migProbe_columnDataType($db, 'tblOrganisationLicences', 'CreatedAt') !== 'timestamp') { return true; }
                if (_migProbe_columnDataType($db, 'tblOrganisationLicences', 'UpdatedAt') !== 'timestamp') { return true; }
                if (!_migProbe_indexExists($db, 'tblOrganisationLicences', 'uniq_OrgLicence')) { return true; }
                if (_migProbe_indexExists($db, 'tblOrganisationLicences', 'idx_OrganisationId')) { return true; }
                if (!_migProbe_indexExists($db, 'tblOrganisationLicences', 'idx_IsActive')) { return true; }
                if (!_migProbe_constraintExists($db, 'tblOrganisationLicences', 'fk_OrgLicence_Org')) { return true; }
                if (!str_contains(_migProbe_columnComment($db, 'tblOrganisationLicences', 'LicenceType'), 'tblLicenceTypes')) { return true; }
            } catch (\Throwable $e) {
                return true;
            }
            return false;
        },
    ],
    'songbook-affiliations' => [
        'script' => 'migrate-songbook-affiliations.php',
        'card' => [
            'title'  => 'Songbook affiliations registry (#670)',
            'body'   => 'Closes the &ldquo;Affiliation lookup table&rdquo; out-of-scope item from'
                      . ' #502. Adds <code>tblSongbookAffiliations</code> as a controlled'
                      . ' vocabulary (Name UNIQUE) so the songbook editor can typeahead-suggest'
                      . ' existing values instead of letting small typing variations create'
                      . ' duplicate entries. Backfills the registry from every distinct non-empty'
                      . ' <code>Affiliation</code> already in <code>tblSongbooks</code>.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Songbook Affiliations Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongbookAffiliations'),
    ],
    'songbook-bibliographic' => [
        'script' => 'migrate-songbook-bibliographic.php',
        'card' => [
            'title'  => 'Songbook bibliographic metadata (#672)',
            'body'   => 'Adds 13 nullable columns to <code>tblSongbooks</code> for canonical'
                      . ' references to the wider bibliographic record: Website / Internet'
                      . ' Archive / Wikipedia URLs, plus the authority identifiers WikiData,'
                      . ' OCLC, OCN, LCP, ISBN, ARK, ISNI, VIAF, LCCN, and LC Class. All'
                      . ' optional; no FKs. Idempotent — safe to re-run.',
            'button' => 'Run Songbook Bibliographic Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'WikidataId'),
    ],
    'songbook-language' => [
        'script' => 'migrate-songbook-language.php',
        'card' => [
            'title'  => 'Songbook language column (#673)',
            'body'   => 'Adds an optional <code>Language</code> column to <code>tblSongbooks</code>'
                      . ' (ISO 639-1 code, NULLable) so a curator can tag a songbook with its'
                      . ' predominant language. Mirrors <code>tblSongs.Language</code> without'
                      . ' the NOT NULL or DEFAULT — empty selection saves as NULL. Idempotent —'
                      . ' safe to re-run.',
            'button' => 'Run Songbook Language Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'Language'),
    ],
    'ietf-bcp47-language' => [
        'script' => 'migrate-ietf-bcp47-language.php',
        'card' => [
            'title'  => 'IETF BCP 47 language tagging (#681)',
            'body'   => 'Brings every <code>Language</code> column on songs, songbooks,'
                      . ' translations and song-requests up to <code>VARCHAR(35)</code> so they'
                      . ' can hold a full IETF BCP 47 tag (language[-script][-region], e.g.'
                      . ' <code>pt-BR</code>, <code>zh-Hans-CN</code>, <code>sr-Latn</code>).'
                      . ' Adds <code>tblScripts</code> (~28 ISO 15924 codes) and'
                      . ' <code>tblRegions</code> (~255 ISO 3166-1 codes + six M.49 area'
                      . ' groupings) for the composite picker\'s typeahead. Idempotent — safe'
                      . ' to re-run.',
            'button' => 'Run IETF BCP 47 Language Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !(_migProbe_tableExists($db, 'tblScripts') || _migProbe_tableExists($db, 'tblLanguageScripts')),
    ],
    'bulk-import-jobs' => [
        'script' => 'migrate-bulk-import-jobs.php',
        'card' => [
            'title'  => 'Bulk Import Jobs Tracking (#676)',
            'body'   => 'Adds <code>tblBulkImportJobs</code> so the Song Editor\'s ZIP import'
                      . ' can run asynchronously: the upload returns <code>{job_id}</code>'
                      . ' immediately, the worker keeps processing in the freed PHP request,'
                      . ' and the browser polls a status endpoint for live progress (% complete).'
                      . ' Lets a curator navigate away while a long import runs; a notification'
                      . ' fires on completion. Idempotent — safe to re-run.',
            'button' => 'Run Bulk Import Jobs Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblBulkImportJobs'),
    ],
    'backfill-legacy-songbook-languages' => [
        'script' => 'migrate-backfill-legacy-songbook-languages.php',
        'card' => [
            'title'  => 'Backfill legacy songbook languages (#735)',
            'body'   => 'Sets <code>Language=\'en\'</code> on the 5 legacy English songbooks'
                      . ' (CP, JP, MP, SDAH, CH) where it isn\'t already set. Required by the'
                      . ' language filter (#734 / #736) — the filter renders only when ≥2'
                      . ' distinct primary subtags exist across songbooks UNION songs, so this'
                      . ' baseline ensures the filter appears the moment any non-English'
                      . ' songbook lands. Idempotent — re-running is safe; rows already set'
                      . ' (e.g. <code>en-GB</code>, <code>en-US</code>) are not touched.',
            'button' => 'Run Legacy Songbook Language Backfill',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblSongbooks', 'Language')) {
                return false;
            }
            try {
                /* @disabled-visible: migration probe (#1765) — reports
                   PHYSICAL schema/data completeness regardless of a
                   songbook's disabled state; a disabled CP/JP/MP/SDAH/CH
                   still needs its Language backfilled. */
                $res = $db->query(
                    "SELECT 1 FROM tblSongbooks
                      WHERE Abbreviation IN ('CP','JP','MP','SDAH','CH')
                        AND (Language IS NULL OR Language = '')
                      LIMIT 1"
                );
                $needs = $res && $res->fetch_row() !== null;
                if ($res) $res->close();
                return $needs;
            } catch (\Throwable $_e) { return false; }
        },
    ],
    'backfill-song-language-from-songbook' => [
        'script' => 'migrate-backfill-song-language-from-songbook.php',
        /* #2137 reviews — MANUAL: EXCLUDED from "Apply all" (the JS bulk runner, the
           no-JS apply-all loop, the pending counter) and from the setup wizard, and
           FILL-ONLY. The first version ran from "Apply all" and overwrote `und`,
           `zxx` and `mul`; the second still rewrote songs in a different ordinary
           language (`yue` and `cmn-Hans` in a `zh` book became `zh`, `de` in an
           `hr` book became `hr`) with no record. Now it only ever fills a song
           with NO language, lists the rest for review, and records every fill.
           `dryRunnable`: a web run without &confirm=1 only reports. */
        'manual'      => true,
        'dryRunnable' => true,
        'card' => [
            'title'  => 'Fill in a missing song language from its songbook (curator\'s decision)',
            'body'   => 'For every songbook that declares ONE language, this gives that language'
                      . ' to member songs that have <strong>no language at all</strong> (empty) —'
                      . ' a curator\'s decision, not a fact the site knows. It <strong>never'
                      . ' changes a song that already has any value</strong>: a real language,'
                      . ' <code>und</code> (not known), <code>mul</code>, <code>zxx</code>, or a'
                      . ' malformed value. Songs whose language differs from their songbook\'s'
                      . ' are <strong>listed</strong> (song, its language, the songbook\'s) for you'
                      . ' to review by hand, never changed. Songbooks with no language, or with'
                      . ' one of those codes, are skipped. Run the <strong>dry run</strong> first:'
                      . ' it lists every song it would fill and every song it leaves for review,'
                      . ' and changes nothing. A confirmed run records each filled song in the'
                      . ' activity log (<code>migration.song_language_backfill</code>, with the old'
                      . ' and new value), so any fill can be traced and undone. Not part of'
                      . ' &ldquo;Apply all&rdquo;. Re-runnable: a filled song is not filled twice.',
            'button' => 'Fill Missing Song Languages (dry-run unless confirmed)',
        ],
        /* Pending while at least one song has NO language in a songbook that
           declares one ordinary language — the only thing the script changes.
           #2137 review round 4: decided with the card's OWN tests
           (mediaLanguageIsBlank() for the song, the tidy-and-ordinary test
           for the songbook), in PHP. It used to ask the database whether
           TRIM(Language) = '', and the column's collation answered
           differently from the card: a tab-only song was "not empty" (so the
           card could fill it while this said "done") and a no-break-space
           song was "empty" (so this said "pending" for ever while the card
           rightly left it alone). The query below only narrows the rows to a
           generous superset — NULL, or no ASCII letter or digit at all, which
           every blank value is — and PHP makes the decision. */
        'probe' => static function (\mysqli $db): bool {
            try {
                if (!_migProbe_columnExists($db, 'tblSongs', 'Language')
                    || !_migProbe_columnExists($db, 'tblSongbooks', 'Language')) {
                    return false;
                }
                require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'media_language.php';
                if (!mediaLanguageReady()) {
                    return false;   // cannot tell `mul` from a language → never claim work is pending
                }
                /* @deleted-visible: migration probe (#1694) — language
                   backfill is PHYSICAL; a hidden row still needs the tag.
                   @disabled-visible: same reasoning, one predicate over
                   (#1765) — a row in a disabled songbook still needs the tag. */
                $res = $db->query(
                    "SELECT b.Language AS bookLang, s.Language AS songLang
                       FROM tblSongs s
                       JOIN tblSongbooks b ON b.Abbreviation = s.SongbookAbbr
                      WHERE b.Language IS NOT NULL AND b.Language <> ''
                        AND (s.Language IS NULL OR s.Language NOT REGEXP '[A-Za-z0-9]')"
                );
                $needs = false;
                $bookFillable = [];   /* songbook language → can the card fill from it? */
                while ($res && ($row = $res->fetch_assoc())) {
                    if (!mediaLanguageIsBlank($row['songLang'] === null ? null : (string)$row['songLang'])) {
                        continue;   /* a value — the card lists it, it never fills it */
                    }
                    $bookLang = (string)$row['bookLang'];
                    if (!isset($bookFillable[$bookLang])) {
                        $bookTag = mediaLanguageTagForStorage($bookLang);
                        $bookFillable[$bookLang] = is_string($bookTag) && mediaLanguageIsOrdinaryLanguage($bookTag);
                    }
                    if ($bookFillable[$bookLang]) {
                        $needs = true;
                        break;
                    }
                }
                if ($res) $res->free();
                return $needs;
            } catch (\Throwable $_e) {
                return false;
            }
        },
    ],
    'songid-prefix-fixup' => [
        'script' => 'migrate-songid-prefix-fixup.php',
        'card' => [
            'title'  => 'Re-prefix SongIds whose SongbookAbbr no longer matches',
            'body'   => 'Before the songbook rename flow was patched to also re-prefix SongIds, renaming'
                      . ' an abbreviation (e.g. <code>HA → HAOLD</code> to free <code>HA</code> for a fresh'
                      . ' scrape) updated <code>tblSongs.SongbookAbbr</code> but left the SongIds carrying'
                      . ' the OLD prefix (<code>HA-0001</code> staying as <code>HA-0001</code> even though'
                      . ' the row now belongs to songbook <code>HAOLD</code>). A subsequent bulk-import of'
                      . ' the original abbreviation then collides on the SongId primary key. This migration'
                      . ' detects every row whose SongId prefix doesn\'t match its <code>SongbookAbbr</code>'
                      . ' and rewrites the prefix (re-prefixing the four child tables that lack'
                      . ' <code>ON UPDATE CASCADE</code> first, then <code>tblSongs.SongId</code>;'
                      . ' the other ~14 child FKs cascade automatically). Rows whose target SongId is'
                      . ' already taken are reported for manual merge rather than silently skipped.'
                      . ' Re-runnable.',
            'button' => 'Run SongId Prefix Fixup',
        ],
        /* TWO reasons to be pending, OR'd (#1690).
         *
         * (a) is the data fix the card was written for. (b) is the migration's
         * STEP 1, which runs unconditionally and adds ON UPDATE CASCADE to four
         * FKs created without it — and which the probe used to be blind to. On
         * an install with clean prefixes but RESTRICT FKs, (a) alone answered
         * "not pending", so the card sat in the collapsed "already applied"
         * expander, "Apply all pending" skipped it, and the only thing that
         * would repair those FKs was never offered — while /manage/editor
         * refused to move any song that had a media row, an external link, an
         * alternative title or a work membership. A probe must detect actual
         * completion of everything its migration does (rule #19), not just the
         * part that named the card.
         *
         * The four constraint names come from SONG_RELOCATE_EXPECTED_SONGID_FKS
         * so the probe, the move's refusal and the migration cannot disagree
         * about which FKs this card owns. */
        'probe' => static function (\mysqli $db): bool {
            /* Read OUTSIDE the try, deliberately. `catch (\Throwable)` would also
               swallow an `Error` from a missing/renamed helper, and this probe's
               fail-shape is `false` = "already applied" — so a typo would hide
               the card forever, which is the very failure #1690 fixed. A DB
               error degrades quietly; a code error must not. */
            $targets = songRelocateFksFixedBy('songid-prefix-fixup');
            try {
                /* (a) Pending whenever any row's SongId prefix disagrees with
                   its declared SongbookAbbr. Self-clears once the migration
                   has run. */
                /* @deleted-visible: migration probe (#1694) — prefix/abbr
                   agreement is PHYSICAL integrity; a hidden drifted row still
                   needs the fixup.
                   @disabled-visible: same reasoning, one predicate over
                   (#1765) — a drifted row in a disabled songbook still needs
                   the fixup. */
                $res = $db->query(
                    "SELECT 1 FROM tblSongs
                      WHERE SongbookAbbr IS NOT NULL
                        AND SongbookAbbr <> ''
                        AND SongbookAbbr <> SUBSTRING_INDEX(SongId, '-', 1)
                      LIMIT 1"
                );
                $needs = $res && $res->fetch_row() !== null;
                if ($res) $res->close();
                if ($needs) { return true; }

                /* (b) …or whenever one of the four cascade targets is present
                   but still not ON UPDATE CASCADE. A constraint that is ABSENT
                   is not this card's business — the migration only re-ALTERs
                   existing FKs, and it reports a missing one as [skip]. */
                foreach ($targets as [$table, , $constraint, ]) {
                    if (_migProbe_fkUpdateRuleNotCascade($db, $table, $constraint)) { return true; }
                }
                return false;
            } catch (\Throwable $_e) {
                return false;
            }
        },
    ],
    'user-preferred-languages' => [
        'script' => 'migrate-user-preferred-languages.php',
        'card' => [
            'title'  => 'User preferred languages column (#736)',
            'body'   => 'Adds <code>tblUsers.PreferredLanguagesJson</code> so a signed-in user'
                      . ' can save their language-filter choice to their account and have it'
                      . ' sync across devices. Stored as a JSON array of IETF BCP 47 primary'
                      . ' subtags (e.g. <code>["en","es"]</code>); NULL or <code>[]</code>'
                      . ' means "show all languages". Idempotent — safe to re-run.',
            'button' => 'Run User Preferred Languages Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblUsers', 'PreferredLanguagesJson'),
    ],
    'iana-language-subtag-registry' => [
        'script' => 'migrate-iana-language-subtag-registry.php',
        'card' => [
            'title'  => 'IETF BCP 47 Reference Data (#738)',
            'body'   => 'Imports the IANA Language Subtag Registry and CLDR English display'
                      . ' names — every language (~8,000), script (~225), region (~305), and'
                      . ' variant (~140) subtag the IETF BCP 47 standard recognises. Uses'
                      . ' bundled snapshots in <code>appWeb/.sql/data/</code>; the picker'
                      . ' autocomplete works completely offline once applied.'
                      . '</p><p class="card-text text-secondary small">'
                      . 'Schema work (idempotent): renames <code>tblScripts</code> →'
                      . ' <code>tblLanguageScripts</code> for clarity, adds'
                      . ' <code>tblLanguageVariants</code>, adds <code>tblLanguages.Scope</code>.'
                      . ' Re-running picks up new rows from a refreshed snapshot without'
                      . ' touching curator-flagged ones.',
            'button' => 'Run IANA + CLDR Import',
            /* The IANA + CLDR card has a paired live-refresh side button +
               status line; rendered after the primary button, inside the
               card body. */
            'extra_html' => '<button type="button"'
                          . ' class="btn btn-outline-warning btn-action ms-2 ' . ($hasCredentials ? '' : 'disabled') . '"'
                          . ' data-action="refresh-iana-cldr">'
                          . '<i class="bi bi-cloud-download me-1" aria-hidden="true"></i>'
                          . 'Refresh from IANA + CLDR (live)</button>'
                          . '<p class="card-text small text-muted mt-2 mb-0" data-iana-refresh-status>'
                          . 'Live refresh fetches the latest IANA registry and CLDR JSON files,'
                          . ' overwrites the bundled snapshots, then re-runs the import.</p>',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblLanguageVariants') || !_migProbe_columnExists($db, 'tblLanguages', 'Scope'),
    ],
    'cldr-native-names' => [
        'script' => 'migrate-cldr-native-names.php',
        'card' => [
            'title'  => 'CLDR Native Names overlay',
            'body'   => 'Backfills <code>tblLanguages.NativeName</code> with each language\'s'
                      . ' self-name — the form a speaker would write in their own locale'
                      . ' ("Deutsch", "日本語", "Tshivenḓa", "العربية"). Sourced from'
                      . ' <code>appWeb/.sql/data/cldr-native-names.json</code> (~316 entries,'
                      . ' generated from <code>cldr-localenames-full</code>; rebuild with'
                      . ' <code>tools/fetch-cldr-native-names.sh</code>). Once applied, the'
                      . ' IETF picker (#681 / #685) shows e.g. "German (Deutsch) — de" instead'
                      . ' of just "German — de". Idempotent — re-running no-ops on rows whose'
                      . ' <code>NativeName</code> already matches.',
            'button' => 'Run CLDR Native Names Overlay',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblLanguages', 'NativeName')) {
                return false;
            }
            $jsonPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.sql'
                      . DIRECTORY_SEPARATOR . 'data'
                      . DIRECTORY_SEPARATOR . 'cldr-native-names.json';
            if (!is_readable($jsonPath)) return false;
            $decoded = json_decode((string)@file_get_contents($jsonPath), true);
            if (!is_array($decoded) || empty($decoded['languages'])) return false;
            $codes = array_map('strtolower', array_keys($decoded['languages']));
            if (!$codes) return false;
            try {
                $placeholders = implode(',', array_fill(0, count($codes), '?'));
                $types        = str_repeat('s', count($codes));
                $stmt = $db->prepare(
                    "SELECT 1 FROM tblLanguages
                      WHERE Code IN ({$placeholders})
                        AND (NativeName IS NULL OR NativeName = '')
                      LIMIT 1"
                );
                $stmt->bind_param($types, ...$codes);
                $stmt->execute();
                $needs = $stmt->get_result()->fetch_row() !== null;
                $stmt->close();
                return $needs;
            } catch (\Throwable $_e) { return false; }
        },
    ],
    'tag-titlecase' => [
        'script' => 'migrate-tag-titlecase.php',
        'card' => [
            'title'  => 'Tag Title-Case Backfill (#762)',
            'body'   => 'Walks <code>tblSongTags</code> and rewrites <code>Name</code> to Title'
                      . ' Case for any row that isn\'t already canonical. The <code>bulk_tag</code>'
                      . ' handler now Title-Cases on every upsert, so new tags land canonical'
                      . ' from creation; this backfill resolves rows that pre-date #762\'s'
                      . ' normalisation. Idempotent — re-runs no-op on canonical rows. Rare'
                      . ' collisions (two rows whose canonical forms would clash) are logged'
                      . ' and left untouched for resolution via the forthcoming /manage/tags'
                      . ' merge UI.',
            'button' => 'Run Tag Title-Case Backfill',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblSongTags')) return false;
            try {
                $res = $db->query(
                    "SELECT 1 FROM tblSongTags
                      WHERE Name <> TRIM(Name)
                         OR Name LIKE '%  %'
                         OR BINARY LEFT(Name, 1) <> UPPER(LEFT(Name, 1))
                      LIMIT 1"
                );
                $needs = $res && $res->fetch_row() !== null;
                if ($res) $res->close();
                return $needs;
            } catch (\Throwable $_e) { return false; }
        },
    ],
    'tblsongs-number-nullable' => [
        'script' => 'migrate-tblsongs-number-nullable.php',
        'card' => [
            'title'  => 'tblSongs.Number nullable (#783)',
            'body'   => 'Aligns the schema with the post-#392 policy that lets songs in'
                      . ' unofficial songbooks (Misc, custom collections) persist'
                      . ' <code>Number</code> as <code>NULL</code>. Without this, the save_song'
                      . ' handler\'s intentional NULL-bind raises mysqli error 1048 ("Column'
                      . ' \'Number\' cannot be null") on every Misc save. Idempotent —'
                      . ' INFORMATION_SCHEMA probe; skips when already nullable.',
            'button' => 'Run tblSongs.Number Nullable Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnIsNullable($db, 'tblSongs', 'Number'),
    ],
    'multi-language-tables' => [
        'script' => 'migrate-multi-language-tables.php',
        'card' => [
            'title'  => 'Multi-language tables (#778 phase A)',
            'body'   => 'Creates <code>tblSongbookLanguages</code> + <code>tblSongLanguages</code>'
                      . ' for the multi-language songbook / song work, and back-fills the legacy'
                      . ' single-tag <code>Language</code> columns into them with'
                      . ' <code>IsPrimary=1</code>. Read paths consuming the legacy columns'
                      . ' continue to work unchanged. Phases B-E of #778 build the chip-list'
                      . ' editors, display surfaces, filter union, and bulk-import auto-link'
                      . ' on top. Idempotent.',
            'button' => 'Run Multi-Language Tables Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongbookLanguages'),
    ],
    'parent-songbooks' => [
        'script' => 'migrate-parent-songbooks.php',
        'card' => [
            'title'  => 'Parent Songbooks (#782 phase A)',
            'body'   => 'Adds <code>tblSongbooks.ParentSongbookId</code> +'
                      . ' <code>ParentRelationship</code> for hierarchical relationships'
                      . ' (translations / editions / abridgements), plus'
                      . ' <code>tblSongbookSeries</code> + <code>tblSongbookSeriesMembership</code>'
                      . ' for peer-to-peer collections (Songs of Fellowship volumes, themed'
                      . ' compilations). Both shapes coexist — a row can carry a parent FK AND'
                      . ' series memberships. Schema only; phases B-E (admin picker, public'
                      . ' display, helpers, bulk-import auto-link) are tracked in #782. Idempotent.',
            'button' => 'Run Parent Songbooks Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'ParentSongbookId'),
    ],
    'song-links' => [
        'script' => 'migrate-song-links.php',
        'card' => [
            'title'  => 'Cross-book Song Links (#807 / #808)',
            'body'   => 'Creates <code>tblSongLinks</code> for the "this hymn appears in multiple'
                      . ' songbooks" relationship (Amazing Grace as MP-031 / CH-376 / SDAH-108 /'
                      . ' SoF-29 / JP-006), plus <code>tblSongLinkSuggestions</code> +'
                      . ' <code>tblSongLinkSuggestionsDismissed</code> for the admin'
                      . ' similar-titled-song candidate list (#808). Distinct from'
                      . ' <code>tblSongTranslations</code> (different-language same hymn) and'
                      . ' <code>tblSongbooks.ParentSongbookId</code> (translated / edition'
                      . ' derivatives at the songbook level). Idempotent.',
            'button' => 'Run Cross-book Song Links Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongLinks'),
    ],
    'songcount-triggers' => [
        'script' => 'migrate-songcount-triggers.php',
        'card' => [
            'title'  => 'SongCount Triggers (#793)',
            'body'   => 'Installs three triggers (<code>AFTER INSERT / UPDATE / DELETE</code>)'
                      . ' on <code>tblSongs</code> so <code>tblSongbooks.SongCount</code>'
                      . ' auto-maintains without any application-side recompute. Lifts the'
                      . ' cache-maintenance responsibility off every current and future write'
                      . ' path. Also runs an initial recompute as part of installation.'
                      . ' Idempotent. On hosts that disallow <code>CREATE TRIGGER</code> the'
                      . ' migration logs a friendly skip cleanly (#815) — PR #792\'s app-side'
                      . ' recompute remains the safety net.',
            'button' => 'Run SongCount Triggers Migration',
        ],
        /* Two-signal probe: applied when EITHER the AFTER INSERT trigger
           exists OR the migration left its `songcount_triggers_attempted`
           sentinel in tblAppSettings. The sentinel covers the host-disallows-
           CREATE-TRIGGER case where the migration's friendly-skip path
           (#815) runs the initial recompute but never installs the trigger
           — pre-sentinel this card stayed pending forever even after
           successful runs. */
        'probe' => static function (\mysqli $db): bool {
            if (_migProbe_triggerExists($db, 'trg_songs_songcount_ai')) return false;
            try {
                $stmt = $db->prepare(
                    "SELECT SettingValue FROM tblAppSettings
                      WHERE SettingKey = 'songcount_triggers_attempted' LIMIT 1"
                );
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                return !($row && (string)$row[0] === '1');
            } catch (\Throwable $_e) { return true; }
        },
    ],
    'songbook-compilers' => [
        'script' => 'migrate-songbook-compilers.php',
        'card' => [
            'title'  => 'Songbook Compilers (#831)',
            'body'   => 'Adds <code>tblSongbookCompilers</code> — a many-to-many join between'
                      . ' <code>tblSongbooks</code> and <code>tblCreditPeople</code> so a hymnal'
                      . ' can record the people who compiled / edited it (e.g. Mission Praise →'
                      . ' Peter Horrobin &amp; Greg Leavers). Distinct from the per-song credit'
                      . ' tables; this is a credit at the <em>songbook</em> level. Carries'
                      . ' SortOrder + an optional Note for edition / co-compiler context.'
                      . ' Idempotent.',
            'button' => 'Run Songbook Compilers Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongbookCompilers'),
    ],
    'alternative-titles' => [
        'script' => 'migrate-alternative-titles.php',
        'card' => [
            'title'  => 'Alternative Titles for Songs &amp; Songbooks (#832)',
            'body'   => 'Adds <code>tblSongAlternativeTitles</code> +'
                      . ' <code>tblSongbookAlternativeTitles</code> so curators can record'
                      . ' multiple "also known as" titles per entity. Used for internal'
                      . ' search (a query for "Faith\'s Review and Expectation" returns'
                      . ' Amazing Grace; "Adventist Hymnal" returns The Church Hymnal) and'
                      . ' surfaced via JSON-LD <code>alternateName</code> for SEO. Each'
                      . ' alt carries optional Note + per-row Language tag (songs only;'
                      . ' lets a Spanish alt of an English hymn be flagged'
                      . ' <code>es</code>). Idempotent.',
            'button' => 'Run Alternative Titles Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongAlternativeTitles'),
    ],
    'external-links' => [
        'script' => 'migrate-external-links.php',
        'card' => [
            'title'  => 'External Links System (#833)',
            'body'   => 'MusicBrainz-style external-links registry for songs, songbooks AND'
                      . ' credit-people. Adds <code>tblExternalLinkTypes</code> (controlled'
                      . ' vocabulary, ~37 seeded types — Hymnary.org, CCLI Songselect, IMSLP,'
                      . ' YouTube, Spotify, Internet Archive, Wikipedia, Wikidata, MusicBrainz,'
                      . ' VIAF, social, …) plus three per-entity join tables'
                      . ' (<code>tblSongbookExternalLinks</code>, <code>tblSongExternalLinks</code>,'
                      . ' <code>tblCreditPersonExternalLinks</code>). Multiple links of the same'
                      . ' type per entity supported (e.g. five Internet Archive scans of one'
                      . ' hymnal). Idempotent — re-runs upsert seed rows by slug without'
                      . ' touching curator-modified IsActive / DisplayOrder.',
            'button' => 'Run External Links Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblExternalLinkTypes')
            || !_migProbe_tableExists($db, 'tblSongbookExternalLinks')
            || !_migProbe_tableExists($db, 'tblSongExternalLinks')
            || !_migProbe_tableExists($db, 'tblCreditPersonExternalLinks'),
    ],
    'backfill-songbook-links' => [
        'script' => 'migrate-backfill-songbook-links.php',
        'card' => [
            'title'  => 'Backfill Songbook URL columns → External Links (#833)',
            'body'   => 'Copies non-empty <code>tblSongbooks.WebsiteUrl</code> /'
                      . ' <code>InternetArchiveUrl</code> / <code>WikipediaUrl</code> values'
                      . ' into <code>tblSongbookExternalLinks</code> with the corresponding'
                      . ' link types. Idempotent — re-runs use a NOT EXISTS guard so duplicate'
                      . ' (SongbookId, LinkType, Url) tuples are no-ops. The legacy columns'
                      . ' stay in place as read-fallbacks for one release cycle.',
            'button' => 'Run Songbook Links Backfill',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblSongbookExternalLinks')
                || !_migProbe_tableExists($db, 'tblExternalLinkTypes')
                || !_migProbe_tableExists($db, 'tblSongbooks')) {
                return false;
            }
            $mappings = [
                'WebsiteUrl'         => 'official-website',
                'InternetArchiveUrl' => 'internet-archive',
                'WikipediaUrl'       => 'wikipedia',
            ];
            foreach ($mappings as $col => $slug) {
                if (!_migProbe_columnExists($db, 'tblSongbooks', $col)) continue;
                try {
                    /* @disabled-visible: migration probe (#1765) — reports
                       PHYSICAL backfill completeness regardless of a
                       songbook's disabled state; a disabled book's legacy
                       URL column still needs its external-link row. */
                    $stmt = $db->prepare(
                        "SELECT 1
                           FROM tblSongbooks b
                           JOIN tblExternalLinkTypes lt ON lt.Slug = ?
                          WHERE b.`{$col}` IS NOT NULL
                            AND LENGTH(TRIM(b.`{$col}`)) > 0
                            AND NOT EXISTS (
                                  SELECT 1 FROM tblSongbookExternalLinks x
                                   WHERE x.SongbookId = b.Id
                                     AND x.LinkTypeId = lt.Id
                                     AND x.Url        = b.`{$col}`
                                )
                          LIMIT 1"
                    );
                    $stmt->bind_param('s', $slug);
                    $stmt->execute();
                    $needs = $stmt->get_result()->fetch_row() !== null;
                    $stmt->close();
                    if ($needs) return true;
                } catch (\Throwable $_e) { /* fall through to next column */ }
            }
            return false;
        },
    ],
    'backfill-credit-person-links' => [
        'script' => 'migrate-backfill-credit-person-links.php',
        'card' => [
            'title'  => 'Backfill Credit-Person Links → External Links (#833)',
            'body'   => 'Migrates rows from the existing <code>tblCreditPersonLinks</code>'
                      . ' (free-text LinkType from #545) into <code>tblCreditPersonExternalLinks</code>.'
                      . ' Maps free-text type strings to controlled-vocabulary slugs'
                      . ' (<code>wikipedia</code> → <code>wikipedia</code>, <code>imslp</code> →'
                      . ' <code>imslp</code>, …). Unrecognised values fall through to'
                      . ' <code>other</code> with the original string preserved in Note.'
                      . ' Idempotent. Legacy <code>tblCreditPersonLinks</code> stays as a'
                      . ' read-fallback for one release cycle.',
            'button' => 'Run Credit-Person Links Backfill',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblCreditPersonExternalLinks')
                || !_migProbe_tableExists($db, 'tblCreditPersonLinks')) {
                return false;
            }
            try {
                $res = $db->query(
                    "SELECT 1
                       FROM tblCreditPersonLinks l
                      WHERE NOT EXISTS (
                            SELECT 1 FROM tblCreditPersonExternalLinks x
                             WHERE x.CreditPersonId = l.CreditPersonId
                               AND x.Url            = l.Url
                      )
                      LIMIT 1"
                );
                $needs = $res && $res->fetch_row() !== null;
                if ($res) $res->close();
                return $needs;
            } catch (\Throwable $_e) { return false; }
        },
    ],
    'works' => [
        'script' => 'migrate-works.php',
        'card' => [
            'title'  => 'Works — composition grouping (#840)',
            'body'   => 'Adds <code>tblWorks</code> + <code>tblWorkSongs</code> +'
                      . ' <code>tblWorkExternalLinks</code> so curators can group multiple'
                      . ' <code>tblSongs</code> rows that represent the same underlying composition'
                      . ' across different songbooks / arrangements / translations'
                      . ' (mirrors MusicBrainz Work ↔ Recording). Each Work carries a canonical'
                      . ' Title, optional ISWC (the international standard code for musical works),'
                      . ' optional Notes, and any number of external links. Also widens'
                      . ' <code>tblExternalLinkTypes.AppliesTo</code> to include <code>\'work\'</code>'
                      . ' and seeds the new flag on the relevant link types. No data backfill'
                      . ' (Works is brand new). Idempotent.',
            'button' => 'Run Works Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblWorks')
            || !_migProbe_tableExists($db, 'tblWorkSongs')
            || (_migProbe_tableExists($db, 'tblExternalLinkTypes')
                && !_migProbe_tableExists($db, 'tblWorkExternalLinks')),
    ],
    'external-link-patterns' => [
        'script' => 'migrate-external-link-patterns.php',
        'card' => [
            'title'  => 'External-Link URL Patterns (#845)',
            'body'   => 'Adds <code>tblExternalLinkPatterns</code> — a curator-editable'
                      . ' table of host / path patterns that maps a pasted URL to its'
                      . ' <code>tblExternalLinkTypes</code> entry. Replaces the JS-hardcoded'
                      . ' rule list shipped in #841 with a DB-driven one so adding a new'
                      . ' provider is a row insert (no code deploy). Sub-domain matching'
                      . ' (suffix vs exact host) and optional path-prefix discrimination'
                      . ' are both supported. Seeds the same provider list shipped in JS'
                      . ' so the auto-detect behaviour is unchanged on first migration.',
            'button' => 'Run External-Link Patterns Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblExternalLinkPatterns'),
    ],
    'extra-streaming-platforms' => [
        'script' => 'migrate-extra-streaming-platforms.php',
        'card' => [
            'title'  => 'Extra Streaming Platforms',
            'body'   => 'Adds Tidal, Deezer, Amazon Music, Pandora, iHeartRadio,'
                      . ' Qobuz, Napster, Anghami, JioSaavn, Yandex Music, Mixcloud'
                      . ' and Audiomack to <code>tblExternalLinkTypes</code> (#833) and'
                      . ' seeds their host patterns into <code>tblExternalLinkPatterns</code>'
                      . ' (#845) so a pasted URL from any of those services auto-detects'
                      . ' to the correct provider in the songs / songbooks / works /'
                      . ' credit-people external-links editors. Idempotent — link types'
                      . ' upsert by Slug, patterns guard on (LinkTypeId, Host, PathPrefix)'
                      . ' before inserting.',
            'button' => 'Run Extra Streaming Platforms Migration',
        ],
        /* Pending when the prerequisite registry tables already exist AND the
           sentinel 'tidal' slug hasn't been seeded yet. Anchored to a single
           sentinel so the probe converges to "applied" once the migration
           runs; using all 12 slugs in an OR-chain would let one curator-deleted
           row keep the card stuck pending forever. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblExternalLinkTypes')
                || !_migProbe_tableExists($db, 'tblExternalLinkPatterns')) {
                return false;
            }
            $stmt = $db->prepare(
                'SELECT 1 FROM tblExternalLinkTypes WHERE Slug = ? LIMIT 1'
            );
            $sentinel = 'tidal';
            $stmt->bind_param('s', $sentinel);
            $stmt->execute();
            $present = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$present;
        },
    ],
    'media-database-providers' => [
        'script' => 'migrate-media-database-providers.php',
        'card' => [
            'title'  => 'Media Database Providers',
            'body'   => 'Adds IMDb, The Movie DB (TMDB), TheTVDB, Letterboxd,'
                      . ' Rotten Tomatoes, Metacritic, AllMovie, TVmaze, Trakt,'
                      . ' JustWatch, MyAnimeList, AniDB and IGDB to'
                      . ' <code>tblExternalLinkTypes</code> (#833) with patterns'
                      . ' in <code>tblExternalLinkPatterns</code> (#845). Forward-'
                      . 'looking groundwork for iLyrics DB + MeedyaDB which will'
                      . ' share the iHymns external-link registry —'
                      . ' <code>AppliesTo</code> is deliberately wide'
                      . ' (<code>song,songbook,person,work</code>) so these surface'
                      . ' on every entity editor. Idempotent — link types upsert'
                      . ' by Slug, patterns guard on (LinkTypeId, Host, PathPrefix)'
                      . ' before inserting.',
            'button' => 'Run Media Database Providers Migration',
        ],
        /* Pending when prerequisite registry tables exist AND the sentinel
           'imdb' slug hasn't been seeded yet. Same single-sentinel pattern
           as extra-streaming-platforms above. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblExternalLinkTypes')
                || !_migProbe_tableExists($db, 'tblExternalLinkPatterns')) {
                return false;
            }
            $stmt = $db->prepare(
                'SELECT 1 FROM tblExternalLinkTypes WHERE Slug = ? LIMIT 1'
            );
            $sentinel = 'imdb';
            $stmt->bind_param('s', $sentinel);
            $stmt->execute();
            $present = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$present;
        },
    ],
    'musicbrainz-style-links' => [
        'script' => 'migrate-musicbrainz-style-links.php',
        'card' => [
            'title'  => 'MusicBrainz-Parity External Links',
            'body'   => 'Adds Myspace, AllMusic, Last.fm, Bandsintown, Genius and'
                      . ' Muzikum.eu to <code>tblExternalLinkTypes</code> (#833) with'
                      . ' patterns in <code>tblExternalLinkPatterns</code> (#845) — the'
                      . ' set of providers commonly surfaced on a MusicBrainz artist'
                      . ' page that iHymns didn\'t yet detect. Idempotent — link types'
                      . ' upsert by Slug, patterns guard on (LinkTypeId, Host, PathPrefix).',
            'button' => 'Run MusicBrainz-Parity External Links Migration',
        ],
        /* Sentinel: 'allmusic' is the most distinctive of the six new slugs
           and is unlikely to collide with anything a curator would manually
           seed. Same single-sentinel pattern as extra-streaming-platforms. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblExternalLinkTypes')
                || !_migProbe_tableExists($db, 'tblExternalLinkPatterns')) {
                return false;
            }
            $stmt = $db->prepare(
                'SELECT 1 FROM tblExternalLinkTypes WHERE Slug = ? LIMIT 1'
            );
            $sentinel = 'allmusic';
            $stmt->bind_param('s', $sentinel);
            $stmt->execute();
            $present = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$present;
        },
    ],
    'credit-person-identifiers' => [
        'script' => 'migrate-credit-person-identifiers.php',
        'card' => [
            'title'  => 'Credit-Person Identifiers (IPI + ISNI)',
            'body'   => 'Creates <code>tblCreditPersonIdentifiers</code> — a unified'
                      . ' MusicBrainz-style identifier table that holds both IPI Name'
                      . ' Numbers (#545) and the new ISNI (International Standard Name'
                      . ' Identifier) rows side by side, with <code>IdentifierType</code>'
                      . ' discriminating. Backfills every existing'
                      . ' <code>tblCreditPersonIPI</code> row over with'
                      . ' <code>IdentifierType = \'ipi\'</code>. The legacy table stays in'
                      . ' place as a one-release rollback snapshot and gets dropped in a'
                      . ' follow-up migration. Idempotent — re-runs use a NOT EXISTS guard.',
            'button' => 'Run Credit-Person Identifiers Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblCreditPersonIdentifiers'),
    ],
    'worldcat-and-secondhandsongs' => [
        'script' => 'migrate-worldcat-and-secondhandsongs.php',
        'card' => [
            'title'  => 'WorldCat + SecondHandSongs Links',
            'body'   => 'Widens the existing <code>oclc-worldcat</code> link type from'
                      . ' <code>AppliesTo = \'songbook\'</code> to'
                      . ' <code>song,songbook,person,work</code> so a curator can attach'
                      . ' a WorldCat / WorldCat Identities URL to a credit-person (every'
                      . ' published author has one) or a song / work. Adds the missing'
                      . ' SecondHandSongs slug — the canonical database of song'
                      . ' originals, cover versions and releases — with its'
                      . ' <code>secondhandsongs.com</code> URL pattern.',
            'button' => 'Run WorldCat + SecondHandSongs Migration',
        ],
        /* Pending when oclc-worldcat is still on its narrow AppliesTo OR when
           the SecondHandSongs slug hasn't been seeded yet. Two checks because
           a curator who runs the migration once shouldn't see it re-surface
           if only one of the two changes is still pending. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblExternalLinkTypes')) {
                return false;
            }
            /* SecondHandSongs slug check. */
            $stmt = $db->prepare(
                'SELECT 1 FROM tblExternalLinkTypes WHERE Slug = ? LIMIT 1'
            );
            $slug = 'secondhandsongs';
            $stmt->bind_param('s', $slug);
            $stmt->execute();
            $hasShs = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            if (!$hasShs) return true;
            /* WorldCat widening check — pending while AppliesTo is still
               just 'songbook' or hasn't been widened to include 'person'. */
            $stmt = $db->prepare(
                "SELECT 1 FROM tblExternalLinkTypes
                  WHERE Slug = 'oclc-worldcat'
                    AND NOT FIND_IN_SET('person', AppliesTo)
                  LIMIT 1"
            );
            $stmt->execute();
            $isNarrow = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return $isNarrow;
        },
    ],
    'canonicalise-existing-isni' => [
        'script' => 'migrate-canonicalise-existing-isni.php',
        'card' => [
            'title'  => 'Canonicalise Existing ISNI Rows',
            'body'   => 'Re-formats every existing ISNI row in'
                      . ' <code>tblCreditPersonIdentifiers</code> through the same'
                      . ' <code>canonicaliseIsni()</code> helper the runtime save path'
                      . ' uses — turning bare-digit storage like'
                      . ' <code>0000000121032683</code> into the canonical ISO 27729'
                      . ' display form <code>0000 0001 2103 2683</code>. Search,'
                      . ' link-out (<code>https://isni.org/isni/&lt;bare&gt;</code>)'
                      . ' and the <code>uk_PersonIdValue</code> UNIQUE constraint all'
                      . ' work better when every ISNI matches the same shape. Idempotent —'
                      . ' rows already canonical are no-ops; duplicate-key races (same'
                      . ' person, two stored renderings of the same ISNI) drop the'
                      . ' redundant row in favour of the canonical one.',
            'button' => 'Run ISNI Canonicalisation Migration',
        ],
        /* Pending when any ISNI row in the identifiers table isn\'t already
           in canonical "NNNN NNNN NNNN NNNX" form. Gated on the prerequisite
           table existing so this card stays hidden on fresh installs that
           haven\'t run migrate-credit-person-identifiers yet. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblCreditPersonIdentifiers')) {
                return false;
            }
            $sql = "SELECT 1 FROM tblCreditPersonIdentifiers
                     WHERE IdentifierType = 'isni'
                       AND IdentifierValue NOT REGEXP '^[0-9]{4} [0-9]{4} [0-9]{4} [0-9]{3}[0-9X]$'
                     LIMIT 1";
            $res = $db->query($sql);
            $hasNonCanonical = $res && $res->fetch_row() !== null;
            if ($res) $res->close();
            return (bool)$hasNonCanonical;
        },
    ],
    'song-media' => [
        'script' => 'migrate-song-media.php',
        'card' => [
            'title'  => 'Song Media Uploads (#853)',
            'body'   => 'Adds <code>tblSongMedia</code> — the unified per-song accompanying-files'
                      . ' table so curators can upload audio (MP3 / M4A / OGG / WAV / FLAC / ALAC),'
                      . ' sheet music (PDF), notation (MusicXML) and MIDI for each song via the'
                      . ' Song Editor. Hybrid storage: PDF / MIDI / MusicXML go to a'
                      . ' <code>MEDIUMBLOB</code> column for atomic backups + transactional gating;'
                      . ' audio goes to <code>appWeb/uploads/songs/&lt;hash&gt;</code> off the public'
                      . ' docroot, served via a gated <code>/song-media/&lt;id&gt;</code> route so'
                      . ' <code>checkContentAccess()</code> applies regardless of backend. The'
                      . ' legacy <code>tblSongs.HasAudio</code> / <code>HasSheetMusic</code> flags'
                      . ' from MissionPraise scraping stay in place as read-fallbacks for one'
                      . ' release cycle. Idempotent.',
            'button' => 'Run Song Media Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblSongMedia'),
    ],
    'song-component-language' => [
        'script' => 'migrate-song-component-language.php',
        'card' => [
            'title'  => 'Song Component Language Override (#858)',
            'body'   => 'Adds <code>Language VARCHAR(35) NULL</code> to'
                      . ' <code>tblSongComponents</code> so a multi-language medley'
                      . ' (e.g. an English carol with a Spanish chorus) can record'
                      . ' the actual language of each verse / chorus / bridge instead'
                      . ' of forcing the whole song under a single'
                      . ' <code>tblSongs.Language</code> tag. <code>NULL</code> means'
                      . ' "inherit from the parent song"; an explicit value overrides'
                      . ' per-component. Public render uses the column to set'
                      . ' <code>lang="…"</code> on each component <code>&lt;div&gt;</code>'
                      . ' (correct screen-reader pronunciation, browser hyphenation)'
                      . ' and to populate the JSON-LD <code>MusicComposition.inLanguage</code>'
                      . ' union. Idempotent.',
            'button' => 'Run Song Component Language Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblSongComponents', 'Language'),
    ],
    'song-arrangement' => [
        'script' => 'migrate-song-arrangement.php',
        'card' => [
            'title'  => 'Song Arrangement Persistence (#892)',
            'body'   => 'Adds <code>ArrangementJson JSON NULL</code> to'
                      . ' <code>tblSongs</code> so the Song Editor\'s Structure-tab'
                      . ' arrangement (an array of indices into <code>components[]</code>'
                      . ' that allows repetition — e.g. a refrain played between every'
                      . ' verse) can finally round-trip through save → reload. Pre-#892'
                      . ' the editor rendered the chips and POSTed the field, but the'
                      . ' server had no column to write into and silently dropped it.'
                      . ' <code>NULL</code> = render in stored <code>SortOrder</code>'
                      . ' (current behaviour); a JSON int-array overrides the order.'
                      . ' Idempotent.',
            'button' => 'Run Song Arrangement Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblSongs', 'ArrangementJson'),
    ],
    'bulk-import-per-songbook' => [
        'script' => 'migrate-bulk-import-per-songbook.php',
        'card' => [
            'title'  => 'Bulk-Import Per-Songbook Breakdown (#906)',
            'body'   => 'Adds <code>PerSongbookJson JSON NULL</code> to'
                      . ' <code>tblBulkImportJobs</code> so the bulk-import flow can'
                      . ' persist a per-songbook breakdown of created / skipped /'
                      . ' failed counts alongside the existing aggregate totals.'
                      . ' Pre-#906 the import notification only said'
                      . ' "Imported X new (Y skipped)" — the curator couldn\'t tell'
                      . ' whether the skips were "songs already in DB" (legitimate'
                      . ' skip) or parse failures (real bug). The new column carries'
                      . ' enough detail to render a per-songbook table in the import'
                      . ' summary. Idempotent.',
            'button' => 'Run Bulk-Import Per-Songbook Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblBulkImportJobs', 'PerSongbookJson'),
    ],
    'bulk-import-phase-label' => [
        'script' => 'migrate-bulk-import-phase-label.php',
        'card' => [
            'title'  => 'Bulk-Import Phase Label (#907)',
            'body'   => 'Adds <code>PhaseLabel VARCHAR(64) NULL</code> to'
                      . ' <code>tblBulkImportJobs</code> so the bulk-import worker'
                      . ' can record its current phase ("walking-zip", "parsing-songs",'
                      . ' "flushing-songbooks", etc.) and the polling frontend can'
                      . ' surface a human-readable status above the progress bar even'
                      . ' at 0% progress. Pre-#907 the curator saw a blank "0%"'
                      . ' indicator for the first several seconds while the worker'
                      . ' was reading the upload, walking the archive index, and'
                      . ' probing the schema — none of which advance the'
                      . ' <code>ProcessedEntries</code> counter. The new column lets'
                      . ' the frontend render "Walking ZIP archive…" so the user'
                      . ' understands progress is happening even when the percentage'
                      . ' isn\'t moving. Idempotent.',
            'button' => 'Run Bulk-Import Phase Label Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblBulkImportJobs', 'PhaseLabel'),
    ],
    'bulk-import-skipped-songids' => [
        'script' => 'migrate-bulk-import-skipped-songids.php',
        'card' => [
            'title'  => 'Bulk-Import Skipped SongIds',
            'body'   => 'Adds <code>SkippedSongIdsJson JSON NULL</code> to'
                      . ' <code>tblBulkImportJobs</code> so the worker can record every'
                      . ' SongId it left untouched (INSERT-only contract). The bulk-import'
                      . ' completion notification gains a "Download skipped SongIds"'
                      . ' button that streams the contents as a CSV — lets the curator'
                      . ' audit specifically WHICH rows the import refused to overwrite'
                      . ' after a re-upload, instead of staring at an opaque "4,661 skipped"'
                      . ' aggregate count. Idempotent.',
            'button' => 'Run Bulk-Import Skipped-SongIds Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblBulkImportJobs', 'SkippedSongIdsJson'),
    ],
    'activity-log-proxy-vpn' => [
        'script' => 'migrate-activity-log-proxy-vpn.php',
        'card' => [
            'title'  => 'Activity Log Proxy/VPN + Per-Request',
            'body'   => 'Adds <code>IpProxyChain</code>, <code>ProxyVpnIndicator</code>'
                      . ' and <code>ProxyVpnDetail</code> columns to <code>tblActivityLog</code>'
                      . ' so every audit row records the real client IP (resolved'
                      . ' through Cloudflare / X-Forwarded-For / X-Real-IP), the'
                      . ' intermediate proxy chain, and a heuristic + (future)'
                      . ' external classification of whether the request came'
                      . ' through a VPN, TOR exit, datacentre, or generic proxy.'
                      . ' Also adds a new <code>tblIpReputation</code> cache table'
                      . ' that the future external-lookup integration writes'
                      . ' through to, so a busy IP doesn\'t pay the lookup'
                      . ' latency on every subsequent request. Pairs with the'
                      . ' per-request shutdown logger that records every'
                      . ' dynamic-PHP request (action=request.success / .failure'
                      . ' / .error) with status code + duration. Idempotent.',
            'button' => 'Run Activity Log Proxy/VPN Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblActivityLog', 'ProxyVpnIndicator'),
    ],
    'email-verification-tokens' => [
        'script' => 'migrate-email-verification-tokens.php',
        'card' => [
            'title'  => 'Email Verification Tokens (#898)',
            'body'   => 'Creates <code>tblEmailVerificationTokens</code> — single-use'
                      . ' SHA-256-hashed tokens backing the verification email fired'
                      . ' on password-based registration. Powered by the new'
                      . ' <code>EmailService</code> abstraction; landed alongside the'
                      . ' real-email-delivery work (replacing the three'
                      . ' <code>error_log</code>-only auth flows). 24-hour expiry,'
                      . ' single-use, FK to <code>tblUsers</code> with cascade. Idempotent.',
            'button' => 'Run Email Verification Tokens Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblEmailVerificationTokens'),
    ],
    'password-reset-token-hash-width' => [
        'script' => 'migrate-password-reset-token-hash-width.php',
        'card' => [
            'title'  => 'Password Reset Token Hash Width (#898 follow-up)',
            'body'   => 'Widens <code>tblPasswordResetTokens.Token</code> from'
                      . ' <code>VARCHAR(48)</code> to <code>CHAR(64)</code> so the'
                      . ' SHA-256 hex hash is stored at full width rather than'
                      . ' silently truncated to 48 chars. Pre-existing rows hold a'
                      . ' 48-char prefix and will fail to validate after the ALTER —'
                      . ' since reset tokens expire in 1 hour, any in-flight tokens'
                      . ' at deploy time naturally cycle out within the hour. Idempotent.',
            'button' => 'Run Password Reset Token Hash Width Migration',
        ],
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
                   FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME   = 'tblPasswordResetTokens'
                    AND COLUMN_NAME  = 'Token'
                  LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) return false; /* table missing — install.php will create it wide */
            $len  = (int)($row['CHARACTER_MAXIMUM_LENGTH'] ?? 0);
            $type = strtolower((string)$row['DATA_TYPE']);
            return !($len >= 64 && $type === 'char');
        })($db),
    ],
    'email-login-token-hashing' => [
        'script' => 'migrate-email-login-token-hashing.php',
        'card' => [
            'title'  => 'Email Login Token Hashing (#898 follow-up)',
            'body'   => 'Flips <code>tblEmailLoginTokens.Token</code> storage from raw'
                      . ' (48-char hex) to SHA-256-hashed (64-char hex). The auth.php'
                      . ' helpers now hash on insert and on lookup; this migration'
                      . ' clears any pre-existing rows so a stale plaintext row can\'t'
                      . ' shadow a freshly-hashed one. Magic-link tokens expire in 10'
                      . ' minutes — any user mid-sign-in at deploy time needs a fresh'
                      . ' code. The 6-digit Code column stays plaintext (low entropy;'
                      . ' the defence is single-use + email-scoped lookup + expiry).'
                      . ' Idempotent via a sentinel in <code>tblAppSettings</code>.',
            'button' => 'Run Email Login Token Hashing Migration',
        ],
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT SettingValue FROM tblAppSettings WHERE SettingKey = 'email_login_token_hashed' LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();
            return !($row && (string)$row[0] === '1');
        })($db),
    ],
    'audio-signing-setting' => [
        'script' => 'migrate-add-audio-signing-setting.php',
        'card' => [
            'title'  => 'Audio Signing Setting (#1358)',
            'body'   => 'Seeds the <code>audio_signing_enabled</code> flag into'
                      . ' <code>tblAppSettings</code> (default <code>0</code> = off). The'
                      . ' second of three dormancy switches for signed-audio sealing —'
                      . ' the others are <code>content_gating_enabled</code> and the'
                      . ' operator-provisioned <code>AUDIO_SIGNING_KEY</code> constant in'
                      . ' <code>.auth/</code>. With this at <code>0</code>, the'
                      . ' offline audio bundle keeps emitting the legacy'
                      . ' <code>/data/audio/&lt;id&gt;.mp3</code> literal (a verified'
                      . ' no-op). No tables or columns — a single non-destructive'
                      . ' <code>INSERT IGNORE</code>, so re-running NEVER resets a value'
                      . ' an operator has flipped to <code>1</code>. Idempotent.',
            'button' => 'Run Audio Signing Setting Migration',
        ],
        /* Pending until the seed row exists; applied once it does. The migration
           INSERT IGNOREs it, so presence == applied. Sentinel-style probe modelled
           on email-login-token-hashing above. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT 1 FROM tblAppSettings WHERE SettingKey = 'audio_signing_enabled' LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();
            return $row === null;   /* row absent → still pending */
        })($db),
    ],
    'places' => [
        'script' => 'migrate-places.php',
        'card' => [
            'title'  => 'Places Registry',
            'body'   => 'Creates <code>tblPlaces</code> as the canonical registry of geographic'
                      . ' locations (suburb / city / state / country) and adds'
                      . ' <code>BirthPlaceId</code> + <code>DeathPlaceId</code> FK columns to'
                      . ' <code>tblCreditPeople</code>. Powers the live location autocomplete'
                      . ' (Photon + Nominatim, both OpenStreetMap) in the Credit People edit'
                      . ' drawer\'s Birth / Death place fields so two curators picking'
                      . ' &ldquo;Sydney&rdquo; resolve to the same row instead of two'
                      . ' near-identical strings. Legacy <code>BirthPlace</code> /'
                      . ' <code>DeathPlace</code> VARCHAR columns stay alongside as'
                      . ' denormalised display strings so reports + read paths don\'t need a'
                      . ' JOIN on every read. Idempotent — safe to re-run.',
            'button' => 'Run Places Registry Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblPlaces'),
    ],
    'places-adoption' => [
        'script' => 'migrate-places-adoption.php',
        'card' => [
            'title'  => 'Places Adoption Sweep',
            'body'   => 'Extends the Places registry FK pattern to four more entities so the'
                      . ' normalised place catalogue spreads beyond Credit People. Adds a'
                      . ' VARCHAR display-string mirror + nullable FK pair on each of'
                      . ' <code>tblSongbooks</code> (<code>PublicationCity</code> /'
                      . ' <code>PublicationCityId</code>),'
                      . ' <code>tblOrganisations</code> (<code>PhysicalCity</code> /'
                      . ' <code>PhysicalCityId</code>),'
                      . ' <code>tblSongs</code> (<code>OriginCity</code> /'
                      . ' <code>OriginCityId</code>) and'
                      . ' <code>tblWorks</code> (<code>OriginCity</code> /'
                      . ' <code>OriginCityId</code>). Unlocks the live location autocomplete'
                      . ' on the Songbook publisher / Organisation profile / Song editor /'
                      . ' Work editor forms. Idempotent — safe to re-run.',
            'button' => 'Run Places Adoption Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'PublicationCityId'),
    ],
    'drop-songbook-name' => [
        'script' => 'migrate-drop-songbook-name.php',
        'card' => [
            'title'  => 'Drop denormalised SongbookName (WS-E #1013)',
            'body'   => 'Removes the denormalised <code>tblSongs.SongbookName</code> column. The'
                      . ' songbook name is now read live via JOIN to <code>tblSongbooks.Name</code>'
                      . ' everywhere, so the per-row copy is dead weight that also drifts when a'
                      . ' songbook is renamed. Data-preserving: BEFORE the drop it ensures every'
                      . ' <code>SongbookAbbr</code> has a <code>tblSongbooks</code> row and'
                      . ' backfills any empty <code>tblSongbooks.Name</code> from the denorm value,'
                      . ' and refuses to drop the column if that preservation step fails.'
                      . ' Idempotent — once the column is gone the migration is a no-op.',
            'button' => 'Drop denormalised SongbookName',
        ],
        /* Pending while the column STILL EXISTS (inverse of the ADD
           migrations above): a DROP is "applied" once the column is gone,
           so the probe self-clears after a successful run. */
        'probe' => static fn(\mysqli $db) => _migProbe_columnExists($db, 'tblSongs', 'SongbookName'),
    ],
    'user-data-sync' => [
        'script' => 'migrate-user-data-sync.php',
        'card' => [
            'title'  => 'User-data DB-first sync (WS-F/G #1018 / #1019)',
            'body'   => 'Adds the two schema pieces the DB-first + auto-sync rewrite of the'
                      . ' user data stores needs: <code>tblUserCustomTags</code> (per-user pool'
                      . ' of custom favourite-tag names — the DB-first counterpart of the'
                      . ' localStorage <code>ihymns_custom_tags</code> array, distinct from the'
                      . ' curator-managed global <code>tblSongTags</code>) and a'
                      . ' <code>Tags</code> JSON column on <code>tblUserFavorites</code> so each'
                      . ' favourite&rsquo;s per-song tags survive a cross-device sync (previously'
                      . ' the sync sent bare song IDs and silently dropped tags). Setlists,'
                      . ' favourites and history already have their server tables; this only'
                      . ' fills the gaps. Data-preserving + idempotent — safe to re-run.',
            'button' => 'Run User-data Sync Migration',
        ],
        /* Pending until BOTH pieces exist — the new table and the new
           column. Either missing keeps the card actionable so the
           dashboard counter only clears once the migration has fully
           landed. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblUserCustomTags')
            || !_migProbe_columnExists($db, 'tblUserFavorites', 'Tags'),
    ],
    'song-history-table' => [
        'script' => 'migrate-song-history.php',
        'card' => [
            'title'  => 'Recently-Viewed history table (#1236)',
            'body'   => 'Creates <code>tblSongHistory</code> on long-running installs that predate it'
                      . ' (fresh installs already get it from schema.sql). Without the table the'
                      . ' <code>song_history</code> API throws, returns <code>{ fallback: true }</code>,'
                      . ' and the client silently falls back to per-device <code>localStorage</code> — so a'
                      . ' signed-in user&rsquo;s Recently-Viewed list differs across devices. The client +'
                      . ' API (#546 / #549 / WS-G #1019) are already built; this only adds the missing'
                      . ' table. Additive + idempotent — safe to re-run.',
            'button' => 'Run Recently-Viewed History Migration',
        ],
        /* Pending until the table exists; self-clears once it has been created. */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongHistory'),
    ],
    'notification-scope-expiry' => [
        'script' => 'migrate-notification-scope-expiry.php',
        'card' => [
            'title'  => 'Notification scope + expiry (#1238)',
            'body'   => 'Adds <code>Environment</code> (NULL = all; alpha / beta / production = that env'
                      . ' only — the three environments share one DB) and <code>ExpiresAt</code>'
                      . ' (NULL = never) to <code>tblNotifications</code>, so an admin broadcast can'
                      . ' target a single environment and/or auto-expire. Additive + idempotent —'
                      . ' safe to re-run.',
            'button' => 'Run Notification Scope + Expiry Migration',
        ],
        /* Pending until BOTH columns exist; self-clears once they have landed. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblNotifications', 'Environment')
            || !_migProbe_columnExists($db, 'tblNotifications', 'ExpiresAt'),
    ],
    'lyric-lines-mirror' => [
        'script' => 'migrate-lyric-lines-mirror.php',
        'card' => [
            'title'  => 'Lyric-lines mirror: chords/notes + backfill (#1235 P1)',
            'body'   => 'Lyric-line normalisation Phase 1 (Option 1). Adds the two per-line homes'
                      . ' <code>tblLyricLines</code> still needed — <code>ChordsJson</code> +'
                      . ' <code>Note</code> — then backfills the WHOLE catalogue into'
                      . ' <code>tblLyricLines</code> from the authoritative <code>tblSongComponents</code>'
                      . ' (line text + part identity + chords + notes + per-component language),'
                      . ' <strong>in place, no re-import</strong>. <code>tblSongComponents</code> stays'
                      . ' authoritative + reads are unchanged; the mirror is the future single source of'
                      . ' truth. Additive + idempotent (delete + reinsert per song) — safe to re-run.',
            'button' => 'Run Lyric-lines Mirror Migration',
        ],
        /* Pending until BOTH per-line columns exist; self-clears once they land.
           (The backfill is idempotent, so re-running after an edit is safe.) */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblLyricLines', 'ChordsJson')
            || !_migProbe_columnExists($db, 'tblLyricLines', 'Note'),
    ],

    'component-line-languages' => [
        'script' => 'migrate-component-line-languages.php',
        'card' => [
            'title'  => 'Per-line language: tblSongComponents.LanguagesJson (#1235 P3)',
            'body'   => 'Adds <code>tblSongComponents.LanguagesJson</code> — a per-line language'
                      . ' parallel array (like <code>ChordsJson</code> / <code>NotesJson</code>) giving'
                      . ' per-line language overrides a durable home that survives lyric-line'
                      . ' reprojection. A line without one inherits the component language'
                      . ' (which inherits <code>tblSongs.Language</code>). Strictly additive +'
                      . ' idempotent, no backfill.',
            'button' => 'Add Per-line Language Column',
        ],
        /* Pending until the column lands; self-clears once it exists. #1235 P4/C6
           resurrection guard: pending only while the JSON era is active (LinesJson present),
           so the C6 drop of LanguagesJson is never undone by an "Apply all" re-run. */
        'probe' => static fn(\mysqli $db) =>
            _migProbe_columnExists($db, 'tblSongComponents', 'LinesJson')
            && !_migProbe_columnExists($db, 'tblSongComponents', 'LanguagesJson'),
    ],

    /* ---- iLyricsDB alignment, pre-deploy (#1044 / #1045 / #1046) ----------
       Shape-readiness so the iHymns DB can become the shared iLyricsDB core
       without a second re-architecture. All three are strictly additive. */
    'songbook-entries' => [
        'script' => 'migrate-add-songbook-entries.php',
        'card' => [
            'title'  => 'Songbook Entries N:N junction (#1044)',
            'body'   => 'Creates <code>tblSongbookEntries</code> (many-to-many song↔songbook) and'
                      . ' backfills one <em>home</em> entry per song from'
                      . ' <code>(SongbookAbbr, Number)</code>. Lets a hymn live in several'
                      . ' hymnals with different numbers, and a future non-Christian song have'
                      . ' zero entries (owned via its artist). Strictly additive —'
                      . ' <code>SongbookAbbr</code> / <code>Number</code> / the <code>SongId</code>'
                      . ' prefix are untouched and nothing reads the junction yet. Idempotent.',
            'button' => 'Run Songbook Entries Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongbookEntries'),
    ],
    'songbook-ischristian' => [
        'script' => 'migrate-songbook-ischristian.php',
        'card' => [
            'title'  => 'Songbook IsChristian filter axis (#1045)',
            'body'   => 'Adds <code>tblSongbooks.IsChristian</code> (default 1, indexed) — the'
                      . ' machine axis that lets iHymns surface only Christian lyrics'
                      . ' (<code>WHERE IsChristian=1</code>) from a shared generic corpus, while'
                      . ' the iLyricsDB core applies no filter. Every existing songbook defaults'
                      . ' to Christian. Idempotent — safe to re-run.',
            'button' => 'Run Songbook IsChristian Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'IsChristian'),
    ],
    'song-explicit-genre' => [
        'script' => 'migrate-song-explicit-genre.php',
        'card' => [
            'title'  => 'Song IsExplicit + Genre (#1046)',
            'body'   => 'Adds two cheap additive columns the generic model carries:'
                      . ' <code>tblSongs.IsExplicit</code> (default 0) and'
                      . ' <code>tblSongs.Genre</code> (free-text, indexed). Genre is a secondary'
                      . ' classification (Hymn / Contemporary Worship / …), NOT the Christian'
                      . ' filter (that is <code>tblSongbooks.IsChristian</code>). Idempotent.',
            'button' => 'Run Song IsExplicit + Genre Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongs', 'IsExplicit'),
    ],
    'normalize-lyrics' => [
        'script' => 'migrate-normalize-lyrics.php',
        'card' => [
            'title'  => 'Normalised lyrics model (#1047)',
            'body'   => 'Creates <code>tblLyrics</code> / <code>tblLyricLines</code> /'
                      . ' <code>tblLyricWords</code> — the generic, timing-capable lyrics model'
                      . ' the shared iLyricsDB core uses and that TTML / word-timing ingest'
                      . ' depends on. Backfills one primary &ldquo;ihymns&rdquo; lyrics per song'
                      . ' and its lines from <code>tblSongComponents.LinesJson</code>.'
                      . ' <strong>Additive</strong> — <code>tblSongComponents</code> stays'
                      . ' authoritative and no read path changes yet;'
                      . ' <code>tblLyricWords</code> starts empty for future timed imports.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Normalised Lyrics Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblLyrics'),
    ],
    'lyric-syllables' => [
        'script' => 'migrate-lyric-syllables.php',
        'card' => [
            'title'  => 'Syllable timing + TTML metadata (#1047 / iLyricsDB #141)',
            'body'   => 'Completes the timing model line → word → <strong>syllable</strong>:'
                      . ' creates <code>tblLyricSyllables</code> (FK to <code>tblLyricWords</code>),'
                      . ' adds <code>tblLyrics.HasSyllableTiming</code>, and adds a lossless'
                      . ' <code>MetaJson</code> column to <code>tblLyricLines</code> /'
                      . ' <code>tblLyricWords</code> / <code>tblLyricSyllables</code> so Apple'
                      . ' Music syllable-synced TTML attributes (ttm:role, itunes:key,'
                      . ' background-vocal, agent) are never discarded on import. Empty until'
                      . ' timed imports populate it. Additive + idempotent.',
            'button' => 'Run Syllable Timing Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblLyricSyllables'),
    ],

    'api-keys' => [
        'script' => 'migrate-api-keys.php',
        'card' => [
            'title'  => 'API keys (machine-to-machine) (#1064)',
            'body'   => 'Creates <code>tblApiKeys</code> so external services (e.g. MeedyaDL)'
                      . ' can authenticate to the lyrics-ingest endpoint with a per-client,'
                      . ' SHA-256-hashed, scoped, revocable key instead of a session. The raw'
                      . ' key is shown once at creation and never stored. Manage keys at'
                      . ' <code>/manage/api-keys</code>. Additive + idempotent.',
            'button' => 'Run API Keys Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblApiKeys'),
    ],

    'song-recording-ids' => [
        'script' => 'migrate-song-recording-ids.php',
        'card' => [
            'title'  => 'Song recording IDs — ISRC/UPC (#1064)',
            'body'   => 'Adds <code>tblSongs.Isrc</code> + <code>tblSongs.Upc</code> (indexed ISRC)'
                      . ' so the lyrics-ingest endpoint can store the recording/release identifiers'
                      . ' MeedyaDL supplies, and the duplicate-songs review page can detect songs that'
                      . ' share an ISRC. Additive + idempotent.',
            'button' => 'Run Song Recording IDs Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongs', 'Isrc'),
    ],

    'song-softref-fks' => [
        'script' => 'migrate-song-softref-fks.php',
        'card' => [
            'title'  => 'Harden soft SongId references (FKs) (#1064)',
            'body'   => 'Adds real FOREIGN KEY constraints to the three columns that referenced'
                      . ' <code>tblSongs.SongId</code> without one'
                      . ' (<code>tblSongRequests.ResolvedSongId</code> → SET NULL;'
                      . ' <code>tblSongRevisions.SongId</code> and'
                      . ' <code>tblSongLinkSuggestionsDismissed.SongIdA/B</code> → CASCADE), after'
                      . ' cleaning any dangling values. The database now guarantees no orphaned'
                      . ' SongId references. Idempotent.',
            'button' => 'Run Soft-Reference FK Hardening',
        ],
        /* A MULTI-OBJECT probe: pending until ALL FOUR constraints exist (#1690).
         *
         * It used to ask about the "representative" fk_Revisions_Song alone, so
         * a PARTIAL apply — the revisions FK added, then one of the dismissed-
         * suggestion ALTERs failing on dangling data — showed the card green
         * with two FKs still missing. That is precisely the multi-object case
         * rule #19 requires an OR-probe for, and it matters more than usual
         * here: a column with no FK leaves no INFORMATION_SCHEMA row at all, so
         * a songbook move stranded every row in it SILENTLY.
         *
         * Each constraint is gated on its own table+column existing, because
         * the migration itself only adds an FK to a column that is there — a
         * minimal install missing tblSongLinkSuggestionsDismissed entirely must
         * not be reported as pending forever. Names come from
         * SONG_RELOCATE_EXPECTED_SONGID_FKS (rule #35). */
        'probe' => static function (\mysqli $db): bool {
            /* Outside the try — see the songid-prefix-fixup probe for why a code
               error must not degrade to "already applied". */
            $targets = songRelocateFksFixedBy('song-softref-fks');
            try {
                foreach ($targets as [$table, $column, $constraint, ]) {
                    if (!_migProbe_columnExists($db, $table, $column))         { continue; }
                    if (!_migProbe_constraintExists($db, $table, $constraint)) { return true; }
                }
                return false;
            } catch (\Throwable $_e) {
                return false;
            }
        },
    ],

    /* ----------------------------------------------------------------------
     * #1066 — one-pass forward-looking schema for interchange fidelity, ingest
     * hardening, identity map. Additive + dormant until the consuming features
     * land; shipped together to avoid a second migration round.
     * -------------------------------------------------------------------- */
    'interchange-fidelity' => [
        'script' => 'migrate-interchange-fidelity.php',
        'card' => [
            'title'  => 'Interchange fidelity — chords/notes/arrangements (#1066)',
            'body'   => 'Adds <code>tblSongComponents.ChordsJson</code> +'
                      . ' <code>NotesJson</code> (lossless chord + presenter-note'
                      . ' round-trip) and creates <code>tblSongArrangements</code>'
                      . ' (named component reorderings the PP7 exporter reads via'
                      . ' <code>IsDefault=1</code>). Additive + idempotent.',
            'button' => 'Run Interchange Fidelity Migration',
        ],
        /* #1235 P4/C6 resurrection guard: "pending" only while the JSON era is active
           (tblSongComponents.LinesJson present). Once C6 drops the payload columns,
           LinesJson is gone and this must NOT report pending — re-running would re-ADD the
           retired ChordsJson. (tblSongArrangements, also created here, survives independently
           and is in schema.sql, so a fresh post-C6 install gets it without this migration.) */
        'probe' => static fn(\mysqli $db) =>
            _migProbe_columnExists($db, 'tblSongComponents', 'LinesJson')
            && !_migProbe_columnExists($db, 'tblSongComponents', 'ChordsJson'),
    ],

    'ingest-review-queue' => [
        'script' => 'migrate-ingest-review-queue.php',
        'card' => [
            'title'  => 'Lyrics review queue + conflicts (#1066)',
            'body'   => 'Creates <code>tblLyricsConflicts</code> +'
                      . ' <code>tblLyricsReviewQueue</code> — a moderation gate'
                      . ' between lyrics ingest and the public read path, so a'
                      . ' conflicting incoming version is queued for review instead'
                      . ' of silently overwriting curated data. Additive + idempotent.',
            'button' => 'Run Lyrics Review Queue Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblLyricsReviewQueue'),
    ],

    'api-key-hardening' => [
        'script' => 'migrate-api-key-hardening.php',
        'card' => [
            'title'  => 'API-key hardening — rate limits + idempotency (#1066)',
            'body'   => 'Adds <code>tblApiKeys.RateLimitPerMin/PerDay</code> and'
                      . ' creates <code>tblApiKeyUsage</code> (rolling counters,'
                      . ' per-scope-ready) + <code>tblApiKeyIdempotency</code>'
                      . ' (safe-retry response cache) for the ingest endpoint.'
                      . ' Additive + idempotent.',
            'button' => 'Run API-Key Hardening Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblApiKeys', 'RateLimitPerMin'),
    ],

    'song-normalized-title' => [
        'script' => 'migrate-song-normalized-title.php',
        'card' => [
            'title'  => 'NormalizedTitle dedup column (#1066)',
            'body'   => 'Adds <code>tblSongs.NormalizedTitle</code> (indexed,'
                      . ' app-maintained fold of <code>Title</code>) and backfills'
                      . ' every song, so duplicate detection + ingest resolution'
                      . ' pre-filter on the index instead of normalising row-by-row'
                      . ' in PHP. Additive + idempotent (backfill re-runnable).',
            'button' => 'Run NormalizedTitle Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongs', 'NormalizedTitle'),
    ],

    'activity-log-observability' => [
        'script' => 'migrate-activity-log-observability.php',
        'card' => [
            'title'  => 'Activity Log observability columns (#1207)',
            'body'   => 'Adds <code>Environment</code> / <code>RequestPath</code> / '
                      . '<code>Referrer</code> / <code>Country</code> to <code>tblActivityLog</code> '
                      . '— the shared DB serves all three environments, so each row records which '
                      . 'env / file / referrer / country it came from. Also adds dormant geo-cache '
                      . 'columns to <code>tblIpReputation</code> for the IP→country resolver (#1208). '
                      . 'Strictly additive + idempotent.',
            'button' => 'Run Activity Log Observability Migration',
        ],
        /* OR-probe (rule #19): pending until EVERY added column exists, so a
           partial apply re-applies instead of showing the card green. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblActivityLog', 'Environment')
            || !_migProbe_columnExists($db, 'tblActivityLog', 'RequestPath')
            || !_migProbe_columnExists($db, 'tblActivityLog', 'Referrer')
            || !_migProbe_columnExists($db, 'tblActivityLog', 'Country')
            || !_migProbe_columnExists($db, 'tblIpReputation', 'CountryCode')
            || !_migProbe_columnExists($db, 'tblIpReputation', 'CountryName')
            || !_migProbe_columnExists($db, 'tblIpReputation', 'GeoLookedUpAt'),
    ],

    'song-link-confidence' => [
        'script' => 'migrate-song-link-confidence.php',
        'card' => [
            'title'  => 'Song-link confidence tiers (#1066)',
            'body'   => 'Adds <code>tblSongLinkSuggestions.Confidence</code>'
                      . ' (high/medium/low) + <code>Signal</code> (detecting'
                      . ' method, e.g. shared-isrc) so curators triage strong-key'
                      . ' matches ahead of fuzzy title guesses. Additive + idempotent.',
            'button' => 'Run Song-Link Confidence Migration',
        ],
        /* Multi-column OR-probe (rule #19): pending until BOTH columns exist.
           A single-column probe on 'Confidence' alone left the card green when
           a partial apply added Confidence but not Signal — Apply-all then
           never re-ran it to add the missing Signal (the addCol calls are each
           idempotent, so a re-run safely adds only what's absent). */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblSongLinkSuggestions', 'Confidence')
            || !_migProbe_columnExists($db, 'tblSongLinkSuggestions', 'Signal'),
    ],

    'song-identity-map' => [
        'script' => 'migrate-song-identity-map.php',
        'card' => [
            'title'  => 'Cross-system identity map + Christian view (#1066)',
            'body'   => 'Adds <code>tblWorks.MusicBrainzWorkMBID</code> (composition'
                      . ' identity), creates <code>tblSongIdentityMap</code>'
                      . ' (recording identity: ISRC/MusicBrainz/Spotify/Genius) and'
                      . ' the <code>v_ChristianSongs</code> read fence. The iLyricsDB'
                      . ' bridge stays gated on the DB-merge decision. Additive + idempotent.',
            'button' => 'Run Identity Map Migration',
        ],
        /* Pending until ALL THREE objects this migration creates exist — the
         * table, the tblWorks column, and the view — so a partial apply (table
         * created but a later step threw) never shows the card as green. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblSongIdentityMap')) {
                return true;
            }
            if (!_migProbe_columnExists($db, 'tblWorks', 'MusicBrainzWorkMBID')) {
                return true;
            }
            $v = $db->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.VIEWS
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'v_ChristianSongs' LIMIT 1"
            );
            return !($v && $v->num_rows > 0);
        },
    ],

    /* ----------------------------------------------------------------------
     * #1088 — per-line lyric enrichment: translations + Genius-style
     * annotations, anchored on tblLyricLines.Id. Additive + dormant until the
     * ingest/UI/display feature work lands.
     * -------------------------------------------------------------------- */
    'line-enrichment' => [
        'script' => 'migrate-line-enrichment.php',
        'card' => [
            'title'  => 'Per-line lyric enrichment — translations + annotations (#1088)',
            'body'   => 'Creates <code>tblLyricLineTranslations</code> (per-line meaning'
                      . ' translation + romanization, modelling the Apple Music TTML'
                      . ' <code>&lt;translation&gt;</code>/<code>&lt;transliteration&gt;</code> tracks)'
                      . ' and <code>tblLyricLineAnnotations</code> (Genius-style explanatory'
                      . ' gloss over a line/phrase span). Both anchor on'
                      . ' <code>tblLyricLines.Id</code>. Additive + idempotent.',
            'button' => 'Run Line Enrichment Migration',
        ],
        /* Pending until BOTH tables exist (multi-table OR-form). */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblLyricLineTranslations')
            || !_migProbe_tableExists($db, 'tblLyricLineAnnotations'),
    ],

    /* ----------------------------------------------------------------------
     * #1090 — enhancement-foundation batch: forward-looking, additive, dormant
     * schema for the next program phase (tune entity, CCLI usage spine, corpus
     * linter, annotation voting, embeddings, live-follow) + request-corrections
     * + ENUM->VARCHAR hardening. Deployable ahead of the consuming features.
     * -------------------------------------------------------------------- */
    'tunes-entity' => [
        'script' => 'migrate-tunes-entity.php',
        'card' => [
            'title'  => 'Tune + meter entity (#1090 P4)',
            'body'   => 'Creates <code>tblTunes</code> + <code>tblTuneAliases</code>'
                      . ' and adds <code>tblSongs.TuneId</code> (FK), promoting the'
                      . ' hymn tune from free-text <code>TuneName</code> to a'
                      . ' first-class entity (metre, MusicBrainz Work). Backfills'
                      . ' from distinct tune names + links songs. Additive + idempotent.',
            'button' => 'Run Tune Entity Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblTunes')
            || !_migProbe_columnExists($db, 'tblSongs', 'TuneId'),
    ],

    /* ----------------------------------------------------------------------
     * Epic #1741 P1 — additive/idempotent/dormant schema batch for the
     * MusicBrainz-shaped catalogue expansion (Musicians/Works/Tunes/Songs).
     * Four cards, one per entity family, per
     * .claude/catalogue-expansion-1741-plan.md §2. Nothing reads or writes
     * any of these new columns/tables yet — zero behaviour change until the
     * later phases (P2 rename, P3 resolver, P4 pages, P5 editor) consume
     * them. 'works-identity' and 'tune-enrichment' both FK to tblTunes, so
     * they are placed AFTER 'tunes-entity' above; each also tolerates being
     * run before it (skip-and-warn on the FK / whole script respectively)
     * rather than erroring, so out-of-order clicks are safe.
     * -------------------------------------------------------------------- */
    'musician-profile' => [
        'script' => 'migrate-musician-profile.php',
        'card' => [
            'title'  => 'Musician profile schema (#1741 P1)',
            'body'   => 'Adds <code>tblCreditPeople.Type/Disambiguation/Biography</code>'
                      . ' (entity-type vocabulary + bio field, backfilled from'
                      . ' <code>IsGroup</code>/<code>IsSpecialCase</code>/<code>Notes</code> — Notes is'
                      . ' copied, not cleared, so the live bio on <code>/people/&lt;slug&gt;</code> keeps'
                      . ' working unchanged), extends <code>tblCreditPersonMembers</code> with a dated'
                      . ' <code>RelationType</code> (member | portrays) and re-keys its UNIQUE constraint,'
                      . ' and widens <code>tblCreditPersonAliases.Type</code> from ENUM to VARCHAR.'
                      . ' Additive, idempotent, dormant — safe to re-run.',
            'button' => 'Run Musician Profile Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until every column, the
           re-keyed UNIQUE (new one present AND old one gone), and the
           widened alias Type all agree the migration fully landed.
           #1741 P2 supersession: post-rename (and on every fresh schema.sql
           install) tblCreditPersonMembers is a VIEW — no INFORMATION_SCHEMA.STATISTICS
           rows — so the uq_group_member_rel index check reads "missing" forever
           (the index now lives on tblMusicianRelations as uq_subject_object_rel),
           wrongly pinning this card "pending" and making "Apply all" retry an
           ALTER that 1347s on a view. tblMusicians is never a view; its existence
           proves P1 fully applied (P2's precondition gate ran it first) — report
           applied. Mirrors the migration script's own short-circuit + P2 Step 0
           (rule #35). See #1824. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblMusicians') && (
                   !_migProbe_columnExists($db, 'tblCreditPeople', 'Type')
                || !_migProbe_columnExists($db, 'tblCreditPeople', 'Disambiguation')
                || !_migProbe_columnExists($db, 'tblCreditPeople', 'Biography')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'RelationType')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'DateFrom')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'DateFromPrecision')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'DateTo')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'DateToPrecision')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'Note')
                || !_migProbe_columnExists($db, 'tblCreditPersonMembers', 'UpdatedAt')
                || !_migProbe_indexExists($db, 'tblCreditPersonMembers', 'uq_group_member_rel')
                || _migProbe_indexExists($db, 'tblCreditPersonMembers', 'uq_group_member')
                || _migProbe_columnDataType($db, 'tblCreditPersonAliases', 'Type') !== 'varchar'
            ),
    ],

    'works-identity' => [
        'script' => 'migrate-works-identity.php',
        'card' => [
            'title'  => 'Works identity schema (#1741 P1)',
            'body'   => 'Adds <code>tblWorks.Ccli</code> (+ <code>uq_ccli</code>),'
                      . ' <code>Subtitle</code>, <code>Disambiguation</code>,'
                      . ' <code>TuneName</code>/<code>TuneId</code> (+ <code>idx_TuneId</code> and the'
                      . ' trailing <code>fk_Works_Tune</code> FK), <code>FirstPublishedYear</code>, and'
                      . ' <code>CopyrightYears</code>/<code>CopyrightHolder</code> — the Work side of the'
                      . ' catalogue-identity expansion, mirroring the tblSongs/tblTunes shapes. The FK'
                      . ' needs <code>tblTunes</code> to exist first (run &ldquo;Tune + meter entity&rdquo;'
                      . ' above if this card warns about it); every other column applies regardless.'
                      . ' Additive, idempotent, dormant — safe to re-run.',
            'button' => 'Run Works Identity Migration',
        ],
        /* Multi-object OR-probe. fk_Works_Tune can never exist before
           tblTunes does, so — correctly — this card stays pending on an
           install that hasn't run 'tunes-entity' yet, even though every
           column this script CAN apply already has been; the registry
           ORDER (this entry after 'tunes-entity') is what resolves that
           for "Apply all pending". */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblWorks', 'Ccli')
            || !_migProbe_columnExists($db, 'tblWorks', 'Subtitle')
            || !_migProbe_columnExists($db, 'tblWorks', 'Disambiguation')
            || !_migProbe_columnExists($db, 'tblWorks', 'TuneName')
            || !_migProbe_columnExists($db, 'tblWorks', 'TuneId')
            || !_migProbe_columnExists($db, 'tblWorks', 'FirstPublishedYear')
            || !_migProbe_columnExists($db, 'tblWorks', 'CopyrightYears')
            || !_migProbe_columnExists($db, 'tblWorks', 'CopyrightHolder')
            || !_migProbe_indexExists($db, 'tblWorks', 'idx_TuneId')
            || !_migProbe_indexExists($db, 'tblWorks', 'uq_ccli')
            || !_migProbe_constraintExists($db, 'tblWorks', 'fk_Works_Tune'),
    ],

    'tune-enrichment' => [
        'script' => 'migrate-tune-enrichment.php',
        'card' => [
            'title'  => 'Tune enrichment schema (#1741 P1)',
            'body'   => 'Adds <code>tblTunes.Subtitle</code>/<code>Disambiguation</code>, creates'
                      . ' <code>tblTuneCredits</code> (Role-discriminated composer/arranger/harmoniser/'
                      . 'source credits, with a reserved dormant <code>CreditPersonId</code> FK) and'
                      . ' <code>tblTuneExternalLinks</code> (mirrors'
                      . ' <code>tblWorkExternalLinks</code>), and widens'
                      . ' <code>tblExternalLinkTypes.Category</code> (ENUM) and'
                      . ' <code>.AppliesTo</code> (SET) to VARCHAR so a future <code>tune</code> value never'
                      . ' needs its own ALTER. Requires <code>tblTunes</code> to exist — run &ldquo;Tune +'
                      . ' meter entity&rdquo; above first if this card warns about it. Additive, idempotent,'
                      . ' dormant — safe to re-run.',
            'button' => 'Run Tune Enrichment Migration',
        ],
        /* Multi-object OR-probe. The whole script is gated on tblTunes
           existing (unlike works-identity, every object here either ALTERs
           tblTunes or FKs to it), so — correctly — this stays pending until
           'tunes-entity' has run; the registry order resolves that. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblTunes', 'Subtitle')
            || !_migProbe_columnExists($db, 'tblTunes', 'Disambiguation')
            || !_migProbe_tableExists($db, 'tblTuneCredits')
            || !_migProbe_tableExists($db, 'tblTuneExternalLinks')
            || _migProbe_columnDataType($db, 'tblExternalLinkTypes', 'Category') !== 'varchar'
            || _migProbe_columnDataType($db, 'tblExternalLinkTypes', 'AppliesTo') !== 'varchar',
    ],

    'song-identity-fields' => [
        'script' => 'migrate-song-identity-fields.php',
        'card' => [
            'title'  => 'Song identity fields (#1741 P1)',
            'body'   => 'Adds <code>tblSongs.Subtitle</code>, <code>Disambiguation</code>,'
                      . ' <code>CopyrightYears</code>/<code>CopyrightHolder</code> (legacy'
                      . ' <code>Copyright</code> kept as-is, not auto-parsed), and'
                      . ' <code>FirstPublishedYear</code>; canonicalises existing'
                      . ' <code>Iswc</code> (to <code>T-NNN.NNN.NNN-C</code>) and <code>Isrc</code> (to a'
                      . ' bare 12-character code) values in place, then adds'
                      . ' <code>idx_Iswc</code>/<code>idx_Ccli</code> so the future /iswc/ and /ccli/'
                      . ' resolvers get an indexed exact match. Unparseable identifier values are left'
                      . ' untouched and logged, never guessed at. Additive, idempotent, dormant — safe'
                      . ' to re-run.',
            'button' => 'Run Song Identity Fields Migration',
        ],
        /* Multi-object OR-probe. The two indexes are created LAST in the
           migration (after both backfills), so their presence is the
           probe's proof the backfills also completed — rule #19 step
           order. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblSongs', 'Subtitle')
            || !_migProbe_columnExists($db, 'tblSongs', 'Disambiguation')
            || !_migProbe_columnExists($db, 'tblSongs', 'CopyrightYears')
            || !_migProbe_columnExists($db, 'tblSongs', 'CopyrightHolder')
            || !_migProbe_columnExists($db, 'tblSongs', 'FirstPublishedYear')
            || !_migProbe_indexExists($db, 'tblSongs', 'idx_Iswc')
            || !_migProbe_indexExists($db, 'tblSongs', 'idx_Ccli'),
    ],

    /* ----------------------------------------------------------------------
     * Epic #1741 P2-A — Musicians rename: SCHEMA + compat views ONLY. App
     * code (routes/actions/log keys/PHP+JS identifiers/entitlement name) is
     * NOT touched here — that is #1741 P2-B, a deliberately separate, later
     * step. Placed immediately after the 4 P1 entries above because it
     * REQUIRES all four to be fully applied first (migrate-musicians-rename
     * .php's own precondition gate refuses to run otherwise, since
     * tune-enrichment's tblTuneCredits carries a foreign key to
     * tblCreditPeople, and a foreign key may only ever reference a base
     * table — never a view, which is what tblCreditPeople becomes the
     * moment this card lands).
     * -------------------------------------------------------------------- */
    'musicians-rename' => [
        'script' => 'migrate-musicians-rename.php',
        'card' => [
            'title'  => 'Musicians rename — schema + compat views (#1741 P2)',
            'body'   => 'Renames the 7 <code>tblCreditPe*/tblCreditPerson*</code> tables to'
                      . ' <code>tblMusician*</code>, renames every <code>CreditPersonId</code>-family'
                      . ' column to <code>MusicianId</code> (or <code>Subject/ObjectMusicianId</code> on'
                      . ' the relation table, renamed from <code>tblCreditPersonMembers</code> to'
                      . ' <code>tblMusicianRelations</code>), renames the indexes/FK constraints that'
                      . ' named the old vocabulary, and creates an UPDATABLE compat <code>VIEW</code>'
                      . ' under every OLD table name so existing app code — every current read and'
                      . ' write against <code>tblCreditPeople</code> etc. — keeps working completely'
                      . ' unchanged. Also widens <code>tblExternalLinkTypes.AppliesTo</code> to carry a'
                      . ' <code>musician</code> token ALONGSIDE the retained legacy <code>person</code>'
                      . ' token (never a destructive rewrite — see the migration file for why).'
                      . ' <strong>Requires</strong> all four #1741 P1 cards above (Musician profile /'
                      . ' Works identity / Tune enrichment / Song identity fields) to be fully applied'
                      . ' first; refuses to run and explains why otherwise. Idempotent — safe to'
                      . ' re-run. The compat views are permanent until a dedicated later drop card'
                      . ' (#1741 P2b, not this one) runs once every docroot serves renamed app code.',
            'button' => 'Run Musicians Rename Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until the table rename, every
           FK-carrying table's column rename, the re-keyed relation UNIQUE index, a
           sample renamed FK constraint (proof Step 4 landed, not just Step 3), AND
           the AppliesTo back-compat token addition have ALL completed.
           NOTE the AppliesTo check is deliberately NOT "has the legacy 'person'
           token been removed" — this migration's whole point is that 'person' is
           KEPT permanently (see migrate-musicians-rename.php's file doc-block) so
           old app code's FIND_IN_SET('person', …) calls never stop matching. The
           real completion signal is "does every row that carries 'person' also
           carry 'musician'" — mirroring the migration's own UPDATE …WHERE guard. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblMusicians'))                              { return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianIdentifiers', 'MusicianId'))     { return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianExternalLinks', 'MusicianId'))   { return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianAliases', 'MusicianId'))         { return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianLinks', 'MusicianId'))           { return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianIPI', 'MusicianId'))             { return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianRelations', 'SubjectMusicianId')){ return true; }
            if (!_migProbe_columnExists($db, 'tblMusicianRelations', 'ObjectMusicianId')) { return true; }
            if (!_migProbe_columnExists($db, 'tblSongbookCompilers', 'MusicianId'))       { return true; }
            if (!_migProbe_columnExists($db, 'tblTuneCredits', 'MusicianId'))             { return true; }
            if (!_migProbe_columnExists($db, 'tblVocalParts', 'MusicianId'))              { return true; }
            if (!_migProbe_indexExists($db, 'tblMusicianRelations', 'uq_subject_object_rel')) { return true; }
            if (!_migProbe_constraintExists($db, 'tblMusicians', 'fk_Musicians_BirthPlace'))  { return true; }
            try {
                if (!_migProbe_tableExists($db, 'tblExternalLinkTypes')) { return false; }
                $res = $db->query(
                    "SELECT 1 FROM tblExternalLinkTypes
                      WHERE FIND_IN_SET('person', AppliesTo) > 0
                        AND FIND_IN_SET('musician', AppliesTo) = 0
                      LIMIT 1"
                );
                $needsToken = $res && $res->fetch_row() !== null;
                if ($res) { $res->close(); }
                return $needsToken;
            } catch (\Throwable $_e) { return false; }
        },
    ],

    'usage-events' => [
        'script' => 'migrate-usage-events.php',
        'card' => [
            'title'  => 'Song usage-event log (#1090 P5)',
            'body'   => 'Creates <code>tblSongUsageEvents</code> — the reportable'
                      . ' "song used on date, in context, by org" spine that backs'
                      . ' CCLI / CCS / OneLicense usage reports. Dormant until the'
                      . ' projection/print/schedule write-hooks land. Additive + idempotent.',
            'button' => 'Run Usage-Event Log Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongUsageEvents'),
    ],

    'quality-findings' => [
        'script' => 'migrate-quality-findings.php',
        'card' => [
            'title'  => 'Corpus-quality linter findings (#1090 P8)',
            'body'   => 'Creates <code>tblSongQualityFindings</code> — one row per'
                      . ' (song, rule) defect, UPSERTed each lint run and triaged'
                      . ' like the review queue, so corpus defects become a finite'
                      . ' assignable worklist. Additive + idempotent.',
            'button' => 'Run Quality-Findings Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongQualityFindings'),
    ],

    'annotation-votes' => [
        'script' => 'migrate-annotation-votes.php',
        'card' => [
            'title'  => 'Annotation votes — sort-only (#1090 P10)',
            'body'   => 'Creates <code>tblLyricAnnotationVotes</code> (one vote per'
                      . ' user per annotation). The tally drives reviewer-queue SORT'
                      . ' ORDER only — it never auto-publishes to the read path.'
                      . ' Additive + idempotent.',
            'button' => 'Run Annotation Votes Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblLyricAnnotationVotes'),
    ],

    'song-embeddings' => [
        'script' => 'migrate-song-embeddings.php',
        'card' => [
            'title'  => 'Song embeddings — semantic search (#1090 P11)',
            'body'   => 'Creates <code>tblSongEmbeddings</code> — the durable vector'
                      . ' cache for semantic search, with a content-hash so an edit'
                      . ' re-embeds only the affected rows (never the whole corpus).'
                      . ' Prepped now, dormant until semantic search ships. Additive + idempotent.',
            'button' => 'Run Song Embeddings Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongEmbeddings'),
    ],

    'live-follow' => [
        'script' => 'migrate-live-follow.php',
        'card' => [
            'title'  => 'Go Live sessions (#1090 P7)',
            'body'   => 'Creates <code>tblLiveFollowSessions</code> — ephemeral'
                      . ' broadcast state for the native "Go Live" feature'
                      . ' (congregants mirror the leader\'s current slide via a join'
                      . ' code). Additive + idempotent.',
            'button' => 'Run Live-Follow Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblLiveFollowSessions'),
    ],

    'live-follow-revision' => [
        'script' => 'migrate-live-follow-revision.php',
        'card' => [
            'title'  => 'Live-follow: StateRevision (#1268)',
            'body'   => 'Adds <code>tblLiveFollowSessions.StateRevision</code> — a'
                      . ' monotonic broadcast counter so web/PWA Live-Follow'
                      . ' followers short-poll cheaply (<code>?since=</code>) without'
                      . ' holding a server connection open. Additive + idempotent;'
                      . ' run the Live-follow sessions migration first.',
            'button' => 'Run Live-Follow Revision Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblLiveFollowSessions', 'StateRevision'),
    ],

    'request-corrections' => [
        'script' => 'migrate-request-corrections.php',
        'card' => [
            'title'  => 'Song-request corrections (#1090 N2)',
            'body'   => 'Extends <code>tblSongRequests</code> with'
                      . ' <code>RequestType</code> + <code>SongId</code> (FK) +'
                      . ' <code>FieldName</code> + <code>OriginalValue</code>/'
                      . '<code>ProposedValue</code> so corrections to an existing'
                      . ' song are captured as a structured before/after diff.'
                      . ' Additive + idempotent.',
            'button' => 'Run Request-Corrections Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongRequests', 'RequestType'),
    ],

    'identifier-media-hardening' => [
        'script' => 'migrate-identifier-media-hardening.php',
        'card' => [
            'title'  => 'Identifier + media hardening (#1090 P6/N6-N7)',
            'body'   => 'Widens <code>tblCreditPersonIdentifiers.IdentifierType</code>'
                      . ' and <code>tblSongMedia.Kind</code> from ENUM to VARCHAR'
                      . ' (new identifier/media kinds need no ALTER) and adds'
                      . ' <code>tblCreditPeople.MusicBrainzArtistMBID</code>.'
                      . ' Data-preserving + idempotent.',
            'button' => 'Run Identifier + Media Hardening',
        ],
        /* Pending until the new column exists AND IdentifierType is widened. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblCreditPeople', 'MusicBrainzArtistMBID')) {
                return true;
            }
            $r = $db->query(
                "SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblCreditPersonIdentifiers'
                    AND COLUMN_NAME = 'IdentifierType' LIMIT 1"
            );
            $row = $r ? $r->fetch_assoc() : null;
            return !$row || strtolower((string)$row['DATA_TYPE']) !== 'varchar';
        },
    ],

    /* ----------------------------------------------------------------------
     * Schema-completeness batch (#1090 audit) — gaps the cross-repo iHymns +
     * iLyricsDB audit found iHymns missing (vocal parts headline). Additive +
     * dormant; anchored on shipped tables.
     * -------------------------------------------------------------------- */
    'vocal-parts' => [
        'script' => 'migrate-vocal-parts.php',
        'card' => [
            'title'  => 'Vocal / singing parts (#1137)',
            'body'   => 'Creates <code>tblVocalParts</code> (per-version singing-part'
                      . ' registry — lead/backing/soloist/duet/named-singer, reusing'
                      . ' <code>tblMusicians</code>) + <code>tblLyricLineVocalParts</code>'
                      . ' + <code>tblLyricWordVocalParts</code> (many-to-many for'
                      . ' duet/unison) — first-class queryable vocal parts vs the'
                      . ' lossless-only MetaJson today. Additive + idempotent.',
            'button' => 'Run Vocal Parts Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblVocalParts'),
    ],

    'song-part-types' => [
        'script' => 'migrate-song-part-types.php',
        'card' => [
            'title'  => 'Song-part types (#1138)',
            'body'   => 'Creates <code>tblSongPartTypes</code> (seeded: Intro/Verse/'
                      . 'Chorus/Bridge/Tag/…) and adds <code>tblLyricLines.PartTypeSlug</code>'
                      . ' so reorder-by-part / part-headers are a JOIN, not a string'
                      . ' match. Additive + idempotent.',
            'button' => 'Run Song-Part Types Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblSongPartTypes')
            || !_migProbe_columnExists($db, 'tblLyricLines', 'PartTypeSlug'),
    ],

    'scripture-index' => [
        'script' => 'migrate-scripture-index.php',
        'card' => [
            'title'  => 'Scripture cross-reference index (#1112)',
            'body'   => 'Creates <code>tblBibleBooks</code> (seeded with the 66-book'
                      . ' OSIS canon) + <code>tblSongScriptureRefs</code> for'
                      . ' browse-by-passage ("every hymn that sets Isaiah 53").'
                      . ' Owner-confirmed; unblocks lectionary. Additive + idempotent.',
            'button' => 'Run Scripture Index Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblBibleBooks')
            || !_migProbe_tableExists($db, 'tblSongScriptureRefs'),
    ],

    'rights-axis' => [
        'script' => 'migrate-rights-axis.php',
        'card' => [
            'title'  => 'Rights axis — availability / royalty IDs / per-action (#1090)',
            'body'   => 'Adds <code>tblSongs.Availability</code> (available|paid_only|'
                      . 'unavailable), <code>tblContentRestrictions.AppliesToAction</code>'
                      . ' (display vs print/export/translate), and creates'
                      . ' <code>tblSongRoyaltyIds</code> (per-song PRO IDs). Additive + idempotent.',
            'button' => 'Run Rights Axis Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblSongs', 'Availability')
            || !_migProbe_tableExists($db, 'tblSongRoyaltyIds')
            || !_migProbe_columnExists($db, 'tblContentRestrictions', 'AppliesToAction'),
    ],

    'search-synonyms' => [
        'script' => 'migrate-search-synonyms.php',
        'card' => [
            'title'  => 'Search synonyms + diacritic folding (#1142 / #1039)',
            'body'   => 'Creates <code>tblSearchSynonyms</code>, adds the'
                      . ' diacritic-folded <code>tblSongs.LyricsTextFolded</code> +'
                      . ' the three folded FULLTEXT indexes'
                      . ' (<code>ft_LyricsTextFolded</code>, <code>ft_NormalizedTitle</code>,'
                      . ' <code>ft_NormTitleLyricsFolded</code>) and backfills the folded'
                      . ' columns for accent/apostrophe-insensitive search'
                      . ' (Miłość↔milosc, aren’t↔arent, Noël↔Noel). Additive + idempotent.',
            'button' => 'Run Search Synonyms Migration',
        ],
        /* #1039 Part A — OR-in the two NEW FULLTEXT indexes AND a backfill-
           completeness data check, so an install that ran the #1142 v1 (column +
           ft_LyricsTextFolded only) correctly RE-PENDS until the read-path
           indexes exist and every lyrics-bearing row has been folded. Gate on
           the INDEXES (not just the column) — a half-migrated install would
           throw on the dual-arm MATCH(). */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblSearchSynonyms')
            || !_migProbe_columnExists($db, 'tblSongs', 'LyricsTextFolded')
            || !_migProbe_indexExists($db, 'tblSongs', 'ft_NormalizedTitle')
            || !_migProbe_indexExists($db, 'tblSongs', 'ft_NormTitleLyricsFolded')
            || _migProbe_hasUnfoldedLyrics($db),
    ],

    'refold-search-columns' => [
        'script' => 'migrate-refold-search-columns.php',
        'card' => [
            'title'  => 'Refold search columns (fold v2, #1908)',
            'body'   => 'Recomputes <code>tblSongs.NormalizedTitle</code> and'
                      . ' <code>tblSongs.LyricsTextFolded</code> with the fixed,'
                      . ' Unicode-preserving fold (#1908 Commit 1) — the old fold'
                      . ' folded every non-Latin title/lyrics (CJK, Cyrillic, Greek,'
                      . ' Thai, …) to an empty string, making those songs invisible to'
                      . ' the folded FULLTEXT/LIKE search arms. Pure data recompute, no'
                      . ' schema change. <strong>Run only after Commit 1 is deployed to'
                      . ' all three docroots</strong> (main/beta/alpha share one DB) —'
                      . ' an older docroot still saving with the old fold would re-stale'
                      . ' rows it writes. Afterwards, re-run'
                      . ' <code>includes/tools/build-song-link-suggestions.php</code> so'
                      . ' fuzzy-duplicate suggestion scores refresh (harmless to defer).'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run Refold Search Columns Migration',
        ],
        /* Sentinel idiom (rule #19), modelled on email-login-token-hashing
           above: pending until the migration's terminal write lands
           tblAppSettings.search_fold_version = '2'. The migration itself
           gates on tblSongs.NormalizedTitle existing and exits WITHOUT
           writing the sentinel when it doesn't (§2 of the #1908 plan) — so
           on a column-less install this probe correctly stays PENDING rather
           than reporting a false "applied". NOT 'manual': safe for
           "Apply all" — a fresh/empty install just walks zero rows. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT SettingValue FROM tblAppSettings WHERE SettingKey = 'search_fold_version' LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();
            return !($row && (string)$row[0] === '2');
        })($db),
    ],

    'source-documents' => [
        'script' => 'migrate-source-documents.php',
        'card' => [
            'title'  => 'Raw-source-document store (#1143)',
            'body'   => 'Creates <code>tblLyricsSourceDocuments</code> — verbatim'
                      . ' ingested carrier docs (LyricsFile YAML / .ilyrics / raw TTML)'
                      . ' for lossless whole-document round-trip. Additive + idempotent.',
            'button' => 'Run Source-Documents Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblLyricsSourceDocuments'),
    ],

    'presentation-themes' => [
        'script' => 'migrate-presentation-themes.php',
        'card' => [
            'title'  => 'Presentation themes + cascade (#1168)',
            'body'   => 'Creates the 8-table presentation-styling groundwork for casting /'
                      . ' projection — reusable <code>tblPresentationThemes</code> + per-display-role'
                      . ' <code>tblPresentationThemeVariants</code> (with background-layer + footer'
                      . ' child tables), the discriminated <code>tblPresentationThemeAssignments</code>'
                      . ' cascade spine, <code>tblPresentationSlideOverrides</code>, theme tags, and a'
                      . ' format-fidelity round-trip carrier. Additive + idempotent + <strong>dormant</strong>'
                      . ' (nothing reads it until the casting/editor feature consumes it).',
            'button' => 'Run Presentation Themes Migration',
        ],
        /* Pending until ALL eight tables exist (multi-object OR-form, mirrors #1088). */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblPresentationThemes')
            || !_migProbe_tableExists($db, 'tblPresentationThemeVariants')
            || !_migProbe_tableExists($db, 'tblPresentationBackgroundLayers')
            || !_migProbe_tableExists($db, 'tblPresentationFooterOverlays')
            || !_migProbe_tableExists($db, 'tblPresentationThemeAssignments')
            || !_migProbe_tableExists($db, 'tblPresentationSlideOverrides')
            || !_migProbe_tableExists($db, 'tblPresentationThemeTags')
            || !_migProbe_tableExists($db, 'tblPresentationFormatFidelity'),
    ],

    'entity-colours' => [
        'script' => 'migrate-entity-colours.php',
        'card' => [
            'title'  => 'Catalogue + Series colours (#1181)',
            'body'   => 'Adds <code>tblCatalogues.Colour</code> + <code>tblSongbookSeries.Colour</code>'
                      . ' (badge hex <code>#RRGGBB</code>, empty = theme default) so catalogues /'
                      . ' collections carry a badge colour and a songbook series defines ONE colour its'
                      . ' member songbooks share. Additive + idempotent.',
            'button' => 'Run Entity Colours Migration',
        ],
        /* Pending until BOTH columns exist (multi-column OR-form). */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblCatalogues', 'Colour')
            || !_migProbe_columnExists($db, 'tblSongbookSeries', 'Colour'),
    ],

    'theme-vocabulary' => [
        'script' => 'migrate-seed-theme-vocabulary.php',
        'card' => [
            'title'  => 'Standard Theme Vocabulary (CCLI / OpenLyrics) (#1152)',
            'body'   => 'Adds <code>tblSongTags.ParentId</code> (self-FK for the 2-level theme'
                      . ' hierarchy), <code>CcliThemeId</code> and <code>Source</code>, then seeds'
                      . ' the standard CCLI / OpenLyrics theme vocabulary'
                      . ' (<code>themelist.txt</code>) marked <code>Source=ccli-openlyrics</code>.'
                      . ' Curators keep adding custom tags; the seed gives Browse-by-Theme and the'
                      . ' tag typeahead a professional, interoperable baseline. Idempotent — re-runs'
                      . ' upsert by name, never duplicating.',
            'button' => 'Run Standard Theme Vocabulary Migration',
        ],
        /* Multi-object OR-probe: pending until all three columns exist AND the
           standard vocabulary has actually been seeded (a partial apply never
           shows the card green). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblSongTags', 'ParentId'))    return true;
            if (!_migProbe_columnExists($db, 'tblSongTags', 'CcliThemeId')) return true;
            if (!_migProbe_columnExists($db, 'tblSongTags', 'Source'))      return true;
            try {
                $res = $db->query("SELECT 1 FROM tblSongTags WHERE Source = 'ccli-openlyrics' LIMIT 1");
                $seeded = $res && $res->fetch_row() !== null;
                if ($res) $res->close();
                return !$seeded;   /* pending while nothing has been seeded */
            } catch (\Throwable $_e) { return false; }
        },
    ],
    'lyric-lines-parttypeslug' => [
        'script' => 'migrate-lyric-lines-parttypeslug.php',
        'card' => [
            'title'  => 'Lyric-line PartTypeSlug backfill (#1138)',
            'body'   => 'Populates <code>tblLyricLines.PartTypeSlug</code> from the free-text'
                      . ' <code>PartType</code> via the <code>tblSongPartTypes</code> allow-list'
                      . ' (the #1138 typed-part column was added but never backfilled — NULL on every'
                      . ' line). Data-only, no schema change. Part of #1235 P4 (lines authoritative) —'
                      . ' the projector now writes the slug on every save too, so the backfill cannot'
                      . ' rot. Idempotent — re-runs touch only rows still NULL; an unrecognised type is'
                      . ' left NULL, never invented.',
            'button' => 'Run PartTypeSlug Backfill',
        ],
        /* Pending while any line with a MAPPABLE PartType still has a NULL slug; the
           JOIN restricts to known vocab so an unknown type never keeps the card red.
           Self-clears once the backfill (+ slug-at-write) have run. Returns not-pending
           on an install lacking the prerequisite column/table. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblLyricLines', 'PartTypeSlug')) return false;
            if (!_migProbe_tableExists($db, 'tblSongPartTypes'))              return false;
            try {
                $res = $db->query(
                    "SELECT 1 FROM tblLyricLines ll
                       JOIN tblSongPartTypes pt ON pt.Slug = LOWER(ll.PartType)
                      WHERE ll.PartTypeSlug IS NULL LIMIT 1"
                );
                $needs = $res && $res->fetch_row() !== null;
                if ($res) { $res->close(); }
                return $needs;
            } catch (\Throwable $_e) { return false; }
        },
    ],

    /* ---- #2063 — cleanup zero-mirrored-line tblSongComponents rows (data-only, manual + gated) ----
       Unblocks G1 of the "Verify Lyrics-Cutover Gate": a tblSongComponents row with NO
       mirrored tblLyricLines child is invisible to the read assembler (lyric_lines_read.php
       is line-driven), so the source count (tblSongComponents) and the assembled count
       permanently disagree for any song carrying this junk — e.g. Psalty-1778530312276's 4
       mis-parsed empty sections. Registered BEFORE the C6 DROP below: cleaning up this junk
       is a prerequisite to a clean pre-drop verify, though both cards are 'manual' so registry
       order doesn't itself enforce anything for either. Dry-run by default; ?confirm=1 to
       delete. Data-only — no schema.sql change. See the migration script's header for the
       full three-clause predicate. */
    'cleanup-zero-line-components' => [
        'script' => 'migrate-cleanup-zero-line-components.php',
        /* #2063 — DATA DELETE + manual-only: EXCLUDED from "Apply all" (both the JS bulk
           runner and the no-JS apply-all loop) and the pending counter — it deletes
           curator-visible tblSongComponents rows, so a routine bulk run must never trigger
           it. A WEB run defaults to report-only; ?confirm=1 (CLI: --confirm) applies. */
        'manual' => true,
        /* Real dry-run report mode (mirrors 'backfill-canonical-songids' / 'reconcile-media-flags'):
           renders a distinct "Dry-run (report only)" link alongside the confirm button. */
        'dryRunnable' => true,
        'card' => [
            'title'  => '⚠ Cleanup zero-line tblSongComponents rows (#2063)',
            'body'   => 'DATA DELETE — removes <code>tblSongComponents</code> rows that mirrored'
                      . ' ZERO <code>tblLyricLines</code> children (mis-parsed empty sections),'
                      . ' which is what makes G1 of the &ldquo;Verify Lyrics-Cutover Gate&rdquo; fail'
                      . ' forever for the songs carrying them (the read assembler is line-driven, so a'
                      . ' childless component is invisible to it while still counting on the source'
                      . ' side). Deletes a row ONLY when it has no mirrored line, its song has real'
                      . ' mirrored content elsewhere (never a blank draft&rsquo;s only sections), AND its'
                      . ' <code>LinesJson</code> does not decode to real, non-empty lines (a genuine'
                      . ' mirror failure is left for the gate to keep flagging, not deleted). Do NOT run'
                      . ' via &ldquo;Apply all&rdquo;. Defaults to <strong>dry-run</strong> (reports the'
                      . ' candidate rows + per-song counts); pass <code>&amp;confirm=1</code> to delete.'
                      . ' Data-only — no schema change. Idempotent — a re-run finds nothing once clean.',
            'button' => 'Cleanup Zero-Line Components (dry-run unless confirmed)',
        ],
        /* Real data-derived probe (rule #19) — never `=> true`. Pending while >= 1 candidate
           row exists under the SAME three-clause predicate the migration deletes by (clause 3
           via JSON_LENGTH, columnExists-gated below). Table-existence-gated so an un-mirrored
           install (no tblLyricLines/tblLyrics yet) reports not-pending, not a STRICT throw. */
        'probe' => static function (\mysqli $db): bool {
            /* @lyrics-version-exempt: (#2076) this checks, across EVERY song
               at once, whether one still has an 'ihymns' version with no
               mirrored line — a set-wide existence probe, not "resolve the
               version for song X". lyricLinesPrimaryLyricsId() answers a
               per-song question and can't be called from inside a
               correlated subquery, so the Source = 'ihymns' filter is
               spelled out by hand here — kept byte-identical on purpose. */
            if (!_migProbe_tableExists($db, 'tblSongComponents')) return false;
            if (!_migProbe_tableExists($db, 'tblLyricLines'))     return false;
            if (!_migProbe_tableExists($db, 'tblLyrics'))         return false;
            try {
                $hasLinesJson = _migProbe_columnExists($db, 'tblSongComponents', 'LinesJson');
                $jsonClause   = $hasLinesJson
                    ? ' AND (sc.LinesJson IS NULL OR JSON_LENGTH(sc.LinesJson) = 0)'
                    : '';   /* fixed PHP-source constant, never user input */
                $res = $db->query(
                    "SELECT 1
                       FROM tblSongComponents sc
                       LEFT JOIN tblLyricLines ll ON ll.ComponentId = sc.Id
                      WHERE ll.Id IS NULL
                        AND EXISTS (
                              SELECT 1
                                FROM tblLyricLines ll2
                                JOIN tblLyrics ly2 ON ly2.Id = ll2.LyricsId
                               WHERE ly2.SongId = sc.SongId AND ly2.Source = 'ihymns'
                            )
                        {$jsonClause}
                      LIMIT 1"
                );
                $pending = ($res && $res->fetch_row() !== null);
                if ($res) { $res->close(); }
                return $pending;
            } catch (\Throwable $_e) {
                return false;
            }
        },
    ],

    /* ---- #1235 P4 / C6 — the DROP (DESTRUCTIVE, manual + gated) ----------------
       Retires the four tblSongComponents JSON payload columns now that tblLyricLines is
       authoritative. Registered LAST (after every ADD migration). alpha/beta/production SHARE
       ONE database, so this is a SINGLE in-place drop run ONCE BY HAND — never per-env (a
       re-run is an idempotent no-op) — only after C4/C5 is live on ALL THREE envs and a soak
       is green, with all three UIs frozen (#1234) + a tested backup. The real safety is in the
       script: Stage 0 ABORTS unless confirm=1 + the C3 verifier sentinel is pre-drop/green/<24h
       + live parity holds — so even an accidental "Apply all pending" is a harmless no-op skip.
       Recovery: regenerate-lines-json-from-lines.php. */
    'retire-component-lines-json' => [
        'script' => 'migrate-retire-component-lines-json.php',
        /* #1235 P4/C6 — DESTRUCTIVE + manual-only: EXCLUDED from "Apply all" (both the JS
           bulk runner and the no-JS apply-all loop) and from the pending counter, and its
           single-run requires confirm=1 (like drop-legacy). Without this, its perpetually-
           "pending" probe would (a) let a routine Apply-all execute the irreversible drop and
           (b) keep the counter stuck non-zero + hard-fail the no-JS bulk run. setup-database.php
           honours `manual` in $migrationManual. */
        'manual' => true,
        'card' => [
            'title'  => '⚠ RETIRE tblSongComponents JSON columns (#1235 P4/C6)',
            'body'   => 'DESTRUCTIVE — drops <code>LinesJson</code> / <code>ChordsJson</code> /'
                      . ' <code>NotesJson</code> / <code>LanguagesJson</code> from'
                      . ' <code>tblSongComponents</code> now that <code>tblLyricLines</code> is the'
                      . ' single source of truth. Do NOT run via "Apply all" — run by hand inside a'
                      . ' #1234 maintenance freeze with a fresh tested backup, AFTER a ≥7-night soak.'
                      . ' It REFUSES to drop unless <code>appWeb/.sql/verify-lyrics-cutover.php'
                      . ' --phase=pre-drop</code> wrote a green sentinel &lt; 24h ago AND live line-count'
                      . ' parity holds. Reversible via <code>regenerate-lines-json-from-lines.php</code>.',
            'button' => 'RETIRE JSON Columns (gated)',
        ],
        /* "Pending" while LinesJson still exists (the drop has not run); self-clears to
           applied once retired. Detects real completion (never always-true). */
        'probe' => static fn(\mysqli $db) =>
            _migProbe_columnExists($db, 'tblSongComponents', 'LinesJson'),
    ],

    'activity-log-microtime' => [
        'script' => 'migrate-activity-log-microtime.php',
        'card' => [
            'title'  => 'Activity Log: microsecond timestamps (#1287)',
            'body'   => 'Widens <code>tblActivityLog.CreatedAt</code> to'
                      . ' <code>TIMESTAMP(6)</code> so log entries capture sub-second'
                      . ' time (<code>logActivity</code> writes <code>NOW(6)</code>) —'
                      . ' forensics / latency / precise sequencing. Idempotent;'
                      . ' one-time column rewrite (opt-in per env).',
            'button' => 'Run Activity-Log Microtime Migration',
        ],
        /* Pending until CreatedAt is TIMESTAMP(6); self-clears once the precision is
           6. Table-absent (fresh install pre-Install) reports not-pending. */
        'probe' => static function (\mysqli $db): bool {
            $r = $db->query(
                "SELECT DATETIME_PRECISION FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME   = 'tblActivityLog'
                    AND COLUMN_NAME  = 'CreatedAt' LIMIT 1"
            );
            $row = $r ? $r->fetch_assoc() : null;
            if ($r) { $r->close(); }
            if ($row === null) { return false; }
            return (int)($row['DATETIME_PRECISION'] ?? 0) < 6;
        },
    ],
    'org-venues' => [
        'script' => 'migrate-org-venues.php',
        'card' => [
            'title'  => 'Org Venues &amp; Service Schedules (#1325)',
            'body'   => 'Creates <code>tblOrgVenues</code> (org physical venues — name, address,'
                      . ' lat/lng + radius, timezone) and <code>tblOrgServiceSchedules</code>'
                      . ' (recurring service times per venue). The forward-looking foundation for'
                      . ' &ldquo;church services&rdquo; (#1323); ships empty, populated by'
                      . ' <code>/manage/venues</code>. Idempotent — safe to re-run.',
            'button' => 'Run Org Venues Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until BOTH tables exist, so a
           partial apply never shows the card green. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblOrgVenues')
            || !_migProbe_tableExists($db, 'tblOrgServiceSchedules'),
    ],
    'songbook-display-abbr' => [
        'script' => 'migrate-songbook-display-abbr.php',
        'card' => [
            'title'  => 'Songbook display label (#1332)',
            'body'   => 'Adds <code>tblSongbooks.DisplayAbbr</code> — an optional free-text label'
                      . ' shown to users in place of the Abbreviation (so a book can display'
                      . ' &ldquo;AH-OLD&rdquo;, &ldquo;Psalty:Kids&rdquo;, …) while the Abbreviation stays'
                      . ' the alphanumeric SongId prefix. Idempotent — safe to re-run.',
            'button' => 'Run Songbook Display Label Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongbooks', 'DisplayAbbr'),
    ],
    'external-systems' => [
        'script' => 'migrate-external-systems.php',
        'card' => [
            'title'  => 'External-system integration hook (#1327)',
            'body'   => 'Creates the DORMANT integration scaffold: <code>tblExternalSystems</code>'
                      . ' (system registry, seeded with a paused <code>webms-intra</code> row) plus'
                      . ' per-entity ref tables <code>tblOrganisationExternalRefs</code>,'
                      . ' <code>tblOrgVenueExternalRefs</code> and'
                      . ' <code>tblOrgServiceScheduleExternalRefs</code> — so orgs / venues / service'
                      . ' times can be linked to WebMS-Intra (or another system) in future without a'
                      . ' second migration. No read/write code consumes them yet. Runs after Org Venues.'
                      . ' Idempotent — safe to re-run.',
            'button' => 'Run External-Systems Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until all four tables exist
           AND the seeded webms-intra registry row is present (the tableExists
           guards short-circuit before the SELECT, so it never runs against a
           missing table under STRICT). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblExternalSystems')) { return true; }
            if (!_migProbe_tableExists($db, 'tblOrganisationExternalRefs')) { return true; }
            if (!_migProbe_tableExists($db, 'tblOrgVenueExternalRefs')) { return true; }
            if (!_migProbe_tableExists($db, 'tblOrgServiceScheduleExternalRefs')) { return true; }
            $r = $db->query("SELECT 1 FROM tblExternalSystems WHERE SystemKey = 'webms-intra' LIMIT 1");
            $seeded = $r && $r->num_rows > 0;
            if ($r) { $r->close(); }
            return !$seeded;
        },
    ],
    'service-mode-sessions' => [
        'script' => 'migrate-service-mode-sessions.php',
        'card' => [
            'title'  => 'Church service sessions (#1335)',
            'body'   => 'Extends <code>tblLiveFollowSessions</code> (NULL-able host + venue/schedule/'
                      . 'occurrence/kind + the 3-docroot <code>Channel</code> discriminator) and creates'
                      . ' <code>tblLiveFollowJoinCodes</code>, <code>tblServicePresence</code> and'
                      . ' <code>tblServicePollCounters</code> — the dormant foundation for congregation'
                      . ' &ldquo;church services&rdquo; (#1323). Runs after Org Venues. Idempotent — safe to re-run.',
            'button' => 'Run Church Service Sessions Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until the spine column AND all
           three new tables exist. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblLiveFollowSessions', 'VenueId')
            || !_migProbe_tableExists($db, 'tblLiveFollowJoinCodes')
            || !_migProbe_tableExists($db, 'tblServicePresence')
            || !_migProbe_tableExists($db, 'tblServicePollCounters'),
    ],
    'service-code-uniqueness' => [
        'script' => 'migrate-service-code-uniqueness.php',
        'card' => [
            'title'  => 'Globally-unique service join codes (#1621)',
            'body'   => 'Makes a LIVE church-service join code unique across the whole install, enforced'
                      . ' by the database. Adds <code>tblLiveFollowJoinCodes.ActiveCode</code> — a STORED'
                      . ' generated column mirroring <code>Code</code> only while'
                      . ' <code>Status</code> is <code>current</code>/<code>previous</code> — under'
                      . ' <code>UNIQUE KEY uq_ActiveCode</code> (MySQL has no filtered index; multiple'
                      . ' NULLs are distinct, so retired rows coexist freely). The original'
                      . ' <code>uq_Session_Code</code> was <em>session</em>-scoped, so two concurrent'
                      . ' services could hold the same code and a typed join was resolved by'
                      . ' freshest-heartbeat — silently joining a congregant to another organisation’s'
                      . ' service, and with it that org’s CCLI unlock. Also documents the new'
                      . ' <code>expired</code> status value, adds <code>idx_Live_Expiry</code> for the'
                      . ' expiry-retirement pass, and retires (status only — <strong>never deletes</strong>)'
                      . ' any pre-existing expired or duplicated live codes so the UNIQUE key can land.'
                      . ' Runs after Church service sessions. Idempotent — safe to re-run.',
            'button' => 'Run Service Join-Code Uniqueness Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until the generated column,
           its UNIQUE key AND the retirement index have all landed, so a partial
           apply (e.g. the column added but the ALTER interrupted before the key)
           never shows the card green. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblLiveFollowJoinCodes', 'ActiveCode')
            || !_migProbe_indexExists($db, 'tblLiveFollowJoinCodes', 'uq_ActiveCode')
            || !_migProbe_indexExists($db, 'tblLiveFollowJoinCodes', 'idx_Live_Expiry'),
    ],

    'song-link-origin' => [
        'script' => 'migrate-song-link-origin.php',
        'card' => [
            'title'  => 'Song-link origin marker (#1125)',
            'body'   => 'Adds <code>tblSongLinks.Origin</code> so a counterpart link records whether it'
                      . ' was created by a curator (<code>manual</code>) or by the #1125 hard-key'
                      . ' auto-promoter (<code>auto-iswc</code> / <code>auto-ccli</code> / <code>auto-isrc</code>).'
                      . ' Keeps auto-links auditable + revertable. Additive, idempotent — safe to re-run;'
                      . ' the auto-linker works without it (writes a Note tag instead) on an un-migrated install.',
            'button' => 'Run Song-Link Origin Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongLinks', 'Origin'),
    ],

    'song-redirects' => [
        'script' => 'migrate-song-redirects.php',
        'card' => [
            'title'  => 'Song permalink redirects (#1343)',
            'body'   => 'Creates <code>tblSongRedirects</code> so a shared permalink'
                      . ' (<code>/song/&lt;SongId&gt;</code>) keeps resolving after a song is merged,'
                      . ' deleted or renamed — a 301 to the replacement, or a friendly &ldquo;removed&rdquo;'
                      . ' tombstone, instead of a dead 404 (the &ldquo;Here To Stay&rdquo; problem). Merge'
                      . ' auto-populates it; delete offers relink-or-tombstone. Idempotent — safe to re-run.',
            'button' => 'Run Song Permalink Redirects Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongRedirects'),
    ],

    'song-public-id' => [
        'script' => 'migrate-song-public-id.php',
        'card' => [
            'title'  => 'Song PublicId / permalink id (#1343-B)',
            'body'   => 'Adds <code>tblSongs.PublicId</code> — an opaque, stable, location-independent'
                      . ' permalink id (Crockford base32) so a shared <code>/song/&lt;id&gt;</code> link'
                      . ' survives the song moving songbook or being renumbered (the SongId stays the'
                      . ' internal key). Backfills every existing song, then adds a UNIQUE index. Idempotent —'
                      . ' <strong>re-run until it reports 0 remaining</strong>, then the UNIQUE is added.',
            'button' => 'Run Song PublicId Migration',
        ],
        /* Pending until the column exists AND every row is backfilled AND the UNIQUE
           index has landed (#1343-B review wfgwvkokd). The index check is NOT redundant
           with the NULL check: MySQL UNIQUE permits multiple NULLs, and an interrupted
           Stage 3 (ADD UNIQUE after the final backfill batch) would otherwise leave the
           card green with no uniqueness constraint — re-running adds it (Stage 3 is
           idempotent), so the card must stay pending to signal the re-run. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblSongs', 'PublicId')
            || _migProbe_hasNullPublicId($db)
            || !_migProbe_indexExists($db, 'tblSongs', 'uniq_PublicId'),
    ],
    'print-templates' => [
        'script' => 'migrate-print-templates.php',
        'card' => [
            'title'  => 'Print templates (#1350)',
            'body'   => 'Creates <code>tblPrintTemplates</code> — curator-authored, block-based print'
                      . ' layouts for the clean song-print path (the 3 built-ins ship in JS; this'
                      . ' stores custom ones built in the <code>/manage/print-templates</code> editor).'
                      . ' Layout is JSON blocks so new block types need no ALTER (rule #20). Idempotent.',
            'button' => 'Run Print Templates Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblPrintTemplates'),
    ],
    'tier-capabilities-json' => [
        'script' => 'migrate-add-tier-capabilities-json.php',
        'card' => [
            'title'  => 'JSON-backed tier capabilities',
            'body'   => 'Adds <code>tblAccessTiers.Capabilities</code> (JSON) — the additive,'
                      . ' schema-free home for NEW gated tier capabilities. The 7 original caps'
                      . ' (<code>CanViewLyrics</code> … <code>RequiresCcli</code>) stay as their own'
                      . ' TINYINT columns (the native-app API contract reads them); future caps live'
                      . ' as named keys inside this one JSON column, so adding a gated feature is a'
                      . ' ONE-LINE change in <code>TIER_CAPS</code> (storage <code>json</code>) — no'
                      . ' further ALTER (rule #20). NULL = no json caps set → each falls back to its'
                      . ' TIER_CAPS default. Idempotent — column-existence guarded, safe to re-run.',
            'button' => 'Run JSON Tier Capabilities Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblAccessTiers', 'Capabilities'),
    ],
    'read-rate-limit' => [
        'script' => 'migrate-add-read-rate-limit.php',
        'card' => [
            'title'  => 'Public-read rate-limit counters (#1354)',
            'body'   => 'Creates <code>tblReadRateLimit</code> — fixed-window request counters'
                      . ' keyed by <em>token-or-IP</em> (not an API key id — that is'
                      . ' <code>tblApiKeyUsage</code>). Backs the lightweight per-requester'
                      . ' rate limiter on the heaviest <strong>public</strong> reads in'
                      . ' <code>api.php</code> (<code>song_detail</code> / <code>search</code> /'
                      . ' <code>bulk_songs</code> / <code>songs_index</code> /'
                      . ' <code>related_songs</code> …) to blunt scraping. The limiter is'
                      . ' <strong>fail-open</strong> — until this runs it is a clean no-op, so'
                      . ' the reads behave exactly as today. Additive, idempotent — safe to re-run.',
            'button' => 'Run Public-Read Rate-Limit Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblReadRateLimit'),
    ],

    'api-key-requests' => [
        'script' => 'migrate-add-api-key-requests.php',
        'card' => [
            'title'  => 'Self-serve API-key requests (Phase D)',
            'body'   => 'Creates <code>tblApiKeyRequests</code> — the self-serve key-request'
                      . ' workflow. An admin (entitlement <code>request_api_keys</code>) requests'
                      . ' a <code>catalogue:read</code> key with a justification; a global admin'
                      . ' reviews it on <code>/manage/api-keys</code> and <strong>approves</strong>'
                      . ' (mints + links the key) or <strong>rejects</strong>. Sensitive scopes'
                      . ' (<code>lyrics:ingest</code>, <code>content:gated</code>) stay'
                      . ' approval-only. Additive, idempotent — safe to re-run.',
            'button' => 'Run Self-Serve API-Key Requests Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblApiKeyRequests'),
    ],

    'creditpeople-date-precision' => [
        'script' => 'migrate-add-creditpeople-date-precision.php',
        'card' => [
            'title'  => 'Credit-people partial dates',
            'body'   => 'Adds <code>tblCreditPeople.BirthDatePrecision</code> + '
                      . '<code>DeathDatePrecision</code> (VARCHAR <code>year|month|day</code>) so a '
                      . 'historical writer with only a known <strong>year</strong> (or month + year) of '
                      . 'birth/death can be recorded — the <code>DATE</code> column stays (partial dates '
                      . 'normalise to the first of the period; existing full dates backfill to '
                      . '<code>day</code>). Additive, idempotent — safe to re-run.',
            'button' => 'Run Credit-People Partial Dates Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblCreditPeople', 'BirthDatePrecision'),
    ],

    'shared-setlist-live-link' => [
        'script' => 'migrate-shared-setlist-live-link.php',
        'card' => [
            'title'  => 'Live-link shared setlists (#1380)',
            'body'   => 'Adds <code>tblSharedSetlists.OwnerUserId</code> (FK to'
                      . ' <code>tblUsers</code>) and <code>SourceSetlistId</code> so a public'
                      . ' share LINKS to the owner&rsquo;s live <code>tblUserSetlists</code> row'
                      . ' instead of freezing a snapshot — the owner&rsquo;s later edits then'
                      . ' reach link-holders. Both NULL = legacy/anonymous snapshot-only share'
                      . ' (existing shares keep working unchanged). Additive, idempotent —'
                      . ' column-existence + constraint-name guarded, safe to re-run.',
            'button' => 'Run Live-Link Shared Setlists Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until BOTH columns exist, so a
           partial apply never shows the card green. Detects real completion. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblSharedSetlists', 'OwnerUserId')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'SourceSetlistId'),
    ],

    'backfill-canonical-songids' => [
        'script' => 'migrate-backfill-canonical-songids.php',
        /* #1380 — DATA REWRITE + manual-only: EXCLUDED from "Apply all" (both the JS bulk
           runner and the no-JS apply-all loop) and the pending counter. A WEB run defaults
           to ?dry=1 REPORT-ONLY and REFUSES to mutate without ?confirm=1, so it can NEVER
           be triggered by an "Apply all" bulk fetch. Renames every draft SongId
           (song-XXXX) to its canonical <Abbr>-NNNN id; FK children cascade automatically,
           the non-FK / JSON stores are rewritten in-band, each song in its own transaction. */
        'manual' => true,
        /* #1380 FIX 4 — this manual migration has a real DRY-RUN: a web run WITHOUT
           &confirm=1 only REPORTS (it refuses to mutate). setup-database.php auto-
           appends &confirm=1 to a `manual` card's run link, so without this flag the
           ONLY button would mutate — denying the WEB-ONLY operator the dry-run-first
           path the script was designed around. `dryRunnable` makes the card ALSO
           render a distinct "Dry-run (report only)" link (no &confirm=1, no type-to-
           confirm) alongside the confirm/apply button, and tailors the manual-card
           copy/confirm wording away from the destructive-DROP defaults. The C6
           JSON-column DROP is `manual` but NOT dryRunnable (it has no report mode), so
           it keeps the drop-only single button. */
        'dryRunnable' => true,
        'card' => [
            'title'  => 'Backfill canonical SongIds (#1380)',
            'body'   => 'DATA REWRITE — renames every legacy draft <code>song-XXXX</code>'
                      . ' SongId to its canonical <code>&lt;Abbr&gt;-NNNN</code> id (the 41 FK'
                      . ' children cascade via <code>ON UPDATE CASCADE</code>; the non-FK / JSON'
                      . ' stores — <code>tblContentRestrictions.EntityId</code>,'
                      . ' <code>tblUserSetlists.SongsJson</code>, <code>tblSharedSetlists.Data</code>'
                      . ' — are rewritten in-band, and a <code>tblSongRedirects</code> row keeps'
                      . ' old permalinks alive). Do NOT run via &ldquo;Apply all&rdquo;. Defaults'
                      . ' to <strong>dry-run</strong> (report only); pass <code>&amp;confirm=1</code>'
                      . ' to mutate. Per-song transactional + idempotent — safe to re-run.',
            'button' => 'Backfill Canonical SongIds (dry-run unless confirmed)',
        ],
        /* "Pending" while ANY draft-id song remains; self-clears to applied once every
           SongId is canonical. Detects real completion from live data (never always-true). */
        'probe' => static function (\mysqli $db): bool {
            try {
                /* @deleted-visible: migration probe (#1694) — a hidden
                   draft-id row still needs its canonical id minted.
                   @disabled-visible: same reasoning, one predicate over
                   (#1765) — a draft-id row in a disabled songbook still
                   needs its canonical id minted. */
                $r = $db->query("SELECT 1 FROM tblSongs WHERE SongId LIKE 'song-%' LIMIT 1");
                $pending = ($r && $r->fetch_row() !== null);
                if ($r) { $r->close(); }
                return $pending;
            } catch (\Throwable $_e) {
                /* Table absent (fresh install pre-Install) → not pending. */
                return false;
            }
        },
    ],

    'user-auth-providers' => [
        'script' => 'migrate-user-auth-providers.php',
        'card' => [
            'title'  => 'Sign in with Apple — provider links + nonce ledger (#1402)',
            'body'   => 'Creates <code>tblUserAuthProviders</code> (external identity-provider'
                      . ' links — Apple <code>sub</code> → iHymns user, refresh-token custody for'
                      . ' account-deletion revocation) and <code>tblAuthNonces</code> (single-use'
                      . ' sign-in nonce ledger, anti-replay). Additive, dormant until the'
                      . ' <code>auth_apple</code> endpoint is called. Idempotent — safe to re-run.',
            'button' => 'Run Auth Providers Migration',
        ],
        /* Multi-object OR-probe (rule #19): a partial apply must never show green. */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblUserAuthProviders')
                                          || !_migProbe_tableExists($db, 'tblAuthNonces'),
    ],

    'analytics-events' => [
        'script' => 'migrate-add-analytics-events.php',
        'card' => [
            'title'  => 'First-party analytics event storage (#1448)',
            'body'   => 'Creates <code>tblAppAnalyticsEvents</code> — storage for the native-app'
                      . ' analytics ingestion endpoint (<code>?action=analytics_ingest</code>).'
                      . ' Deliberately carries NO user/device identifier and NO IP address column'
                      . ' (see <code>includes/analytics_ingest.php</code>&rsquo;s header for the'
                      . ' full PII/retention stance) — abuse mitigation is via per-IP rate limiting'
                      . ' on the endpoint itself, never by retaining IP alongside the event.'
                      . ' Additive, idempotent — safe to re-run.',
            'button' => 'Run Analytics Events Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblAppAnalyticsEvents'),
    ],

    'gating-registry' => [
        'script' => 'migrate-add-gating-registry.php',
        'card' => [
            'title'  => 'Admin-configurable feature gating (#1481 P1)',
            'body'   => 'Creates <code>tblGatingCapabilities</code> (admin-defined capability'
                      . ' DEFINITIONS — each enabled row is unioned into the code'
                      . ' <code>TIER_CAPS</code> registry by <code>tierCapsEffective()</code>, so a'
                      . ' Global Admin can define a new gated feature from'
                      . ' <code>/manage/feature-gating</code> with no code deploy) and'
                      . ' <code>tblGatingRules</code> (P2 schema, created now per rule #20 — the'
                      . ' enforcement loop that reads it is a separate, not-yet-built change; rows'
                      . ' are born disabled). Both additive — with'
                      . ' <code>tblGatingCapabilities</code> empty, every surface (the'
                      . ' <code>/manage/tiers</code> matrix, the <code>access_tiers</code>/'
                      . ' <code>tier_check</code> API, content-gating enforcement) behaves'
                      . ' byte-identically to before this migration. Idempotent — safe to re-run.',
            'button' => 'Run Admin-Configurable Feature Gating Migration',
        ],
        /* Multi-object OR-probe (rule #19/#20): pending until BOTH tables exist, so a
           partial apply (e.g. the first CREATE TABLE lands, the second fails) never
           shows the card green. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblGatingCapabilities')
            || !_migProbe_tableExists($db, 'tblGatingRules'),
    ],

    /* ---- #1466 P3 — the gated encrypt-in-place migration (DATA REWRITE, manual + gated) ----
       Encrypts the 8 flagged tblAppSettings secret values (SMTP/API keys, SIWA .p8) in place
       under the master key and flips secret_encryption_active=1. NOT destructive (readers
       decrypt transparently; reversible while the key exists) but still one-shot + manual +
       confirm=1-gated, mirroring the #1235 P4/C6 drop's Stage-0 model — running it before the
       P1 decrypt-capable readers are live on ALL 3 docroots would strand a lagging docroot with
       ciphertext it can't decrypt (the prod-stale hazard .claude/secret-encryption-strategy.md
       §7 exists to prevent). The real safety is in the script: Stage 0 REFUSES unless confirm=1
       + a master key is loaded + the cross-docroot sentinel round-trips green (§8). */
    'secret-encrypt-inplace' => [
        'script' => 'migrate-secret-encrypt-inplace.php',
        /* #1466 P3 — GATED, not destructive: EXCLUDED from "Apply all" (both the JS bulk
           runner and the no-JS apply-all loop) and from the pending counter, and its single
           run requires confirm=1 (like drop-legacy / the C6 JSON-column drop). Without this,
           a routine Apply-all could re-wrap plaintext secrets before every docroot can
           decrypt them. setup-database.php honours `manual` in $migrationManual. */
        'manual' => true,
        'card' => [
            'title'  => '🔐 Encrypt secrets at rest — ENCRYPT-IN-PLACE (#1466)',
            'body'   => 'One-shot: encrypts the 8 secret <code>tblAppSettings</code> values'
                      . ' (SMTP/API keys, SIWA <code>.p8</code>) under the master key and flips'
                      . ' <code>secret_encryption_active=1</code>. REFUSES to run unless a master'
                      . ' key is loaded AND the cross-docroot sentinel round-trips GREEN on this'
                      . ' docroot. Run ONLY after the P1 readers + the key are live on ALL 3'
                      . ' docroots with identical fingerprints (strategy §7/§8). Non-destructive'
                      . ' (readers decrypt transparently); reversible only while the key exists.',
            'button' => 'Encrypt secrets at rest (gated)',
        ],
        /* PENDING (true) until the cutover flag is set. A bound read of the
           secret_encryption_active row — never a hardcoded static-true (CI's
           test-migration-registry.php bans that pattern). */
        'probe' => static function (\mysqli $db): bool {
            try {
                $stmt = $db->prepare("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = 'secret_encryption_active' LIMIT 1");
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                return !($row && (string)$row[0] === '1');
            } catch (\Throwable $_e) { return true; }
        },
    ],

    'creditperson-maiden-surname' => [
        'script' => 'migrate-add-creditperson-maiden-surname.php',
        'card' => [
            'title'  => 'Credit-person maiden surname (#1501)',
            'body'   => 'Adds <code>tblCreditPeople.MaidenSurname</code> (VARCHAR(100), optional) '
                      . 'so a curator can record a writer/composer&rsquo;s birth surname when it '
                      . 'differs from the current <code>Surname</code> (#934), without touching the '
                      . 'canonical <code>Name</code> the song-credit tables cite. Additive, '
                      . 'idempotent — safe to re-run.',
            'button' => 'Run Credit-Person Maiden Surname Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblCreditPeople', 'MaidenSurname'),
    ],
    'creditperson-members' => [
        'script' => 'migrate-add-creditperson-members.php',
        'card' => [
            'title'  => 'Credit-person Group membership (#1502)',
            'body'   => 'Adds <code>tblCreditPersonMembers</code> so a &ldquo;Group / band / '
                      . 'collective&rdquo; credit person (<code>IsGroup</code>, #585) can list its '
                      . 'individual member people &mdash; each an ordinary registry row of their own. '
                      . 'Both FKs cascade-delete; a UNIQUE key prevents duplicate membership. '
                      . 'Additive, idempotent — safe to re-run.',
            'button' => 'Run Credit-Person Group Membership Migration',
        ],
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblCreditPersonMembers'),
    ],

    /* ----------------------------------------------------------------------
     * Apple Phase-2 live schema batch (#1407/#1408/#1409/#1410) — one-pass
     * forward-looking schema for the whole "drive the TV / remote-control /
     * device pairing" native-app family (rule #20). Additive + dormant until
     * each consuming PR ships and starts reading/writing these columns/
     * tables. See migrate-apple-phase2-live-schema.php's header for the
     * five-object breakdown.
     * -------------------------------------------------------------------- */
    'apple-phase2-live-schema' => [
        'script' => 'migrate-apple-phase2-live-schema.php',
        'card' => [
            'title'  => 'Apple Phase-2 live schema batch (#1407/#1408/#1409/#1410)',
            'body'   => 'One-pass forward-looking schema (rule #20) for the upcoming native '
                      . '"drive the TV / remote-control / device pairing" feature family: adds '
                      . '<code>tblServicePresence.Role</code> (congregant/projector poll budget, #1406) '
                      . 'and <code>tblApiTokens.DeviceName/Platform/AppVersion/LastSeenAt</code> (#1409), '
                      . 'and creates <code>tblAuthDeviceCodes</code> (RFC 8628 device-code pairing, #1407), '
                      . '<code>tblSessionControlTokens</code> (scoped remote-control delegation, #1408), and '
                      . '<code>tblApnsTokens</code> (device + Live Activity push tokens, #1410). '
                      . '<code>tblAuthDeviceCodes</code> now has real consumers — the '
                      . '<code>auth_device_code_request</code>/<code>_poll</code>/<code>_link_lookup</code>/'
                      . '<code>_approve</code>/<code>_deny</code> API actions + the <code>/link</code> page '
                      . '(#1407, table-existence-gated so this card must be applied first) — while '
                      . '<code>tblSessionControlTokens</code>/<code>tblApnsTokens</code> and the two ALTERed '
                      . 'columns stay dormant (additive/nullable-or-defaulted, no existing read/write changes) '
                      . 'until their own PRs (#1408/#1409/#1410) ship. Additive, idempotent — safe to re-run.',
            'button' => 'Run Apple Phase-2 Live Schema Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until EVERY one of the five
           objects exists, so a partial apply (e.g. the connection dropped after
           the first two ALTERs but before the three CREATE TABLEs) never shows
           the card green — "Apply all pending" would otherwise skip the rest. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblServicePresence', 'Role')
            || !_migProbe_columnExists($db, 'tblApiTokens', 'DeviceName')
            || !_migProbe_columnExists($db, 'tblApiTokens', 'Platform')
            || !_migProbe_columnExists($db, 'tblApiTokens', 'AppVersion')
            || !_migProbe_columnExists($db, 'tblApiTokens', 'LastSeenAt')
            || !_migProbe_tableExists($db, 'tblAuthDeviceCodes')
            || !_migProbe_tableExists($db, 'tblSessionControlTokens')
            || !_migProbe_tableExists($db, 'tblApnsTokens'),
    ],

    /* ----------------------------------------------------------------------
     * #1668 — remove the dead, self-misdescribing `ccli_validation_enabled`
     * setting. Nothing has ever read the key, but its seeded description
     * presented it as the CCLI enforcement switch, so an operator flipping it
     * to 1 would believe copyright enforcement was live when nothing had
     * changed. schema.sql's copy was corrected in #1640, but INSERT IGNORE
     * means existing installs kept the false text — only a migration reaches
     * them. Non-destructive in any meaningful sense (zero readers), so NOT
     * flagged `manual`: it should run as part of "Apply all pending".
     * -------------------------------------------------------------------- */
    'remove-ccli-validation-setting' => [
        'script' => 'migrate-remove-ccli-validation-setting.php',
        'card' => [
            'title'  => 'Remove dead ccli_validation_enabled setting (#1668)',
            'body'   => 'Deletes the <code>ccli_validation_enabled</code> row from'
                      . ' <code>tblAppSettings</code>. Nothing in the codebase has ever read'
                      . ' this key, yet its description called it the CCLI enforcement switch —'
                      . ' so setting it to <code>1</code> enforced nothing while looking like it'
                      . ' did. The real controls are <code>content_gating_enabled</code> plus'
                      . ' <code>require_licence:ccli</code> rows in'
                      . ' <code>tblContentRestrictions</code>, with the licence itself resolved'
                      . ' by <code>userHasValidCcli()</code> (#1668). No tables, no columns, no'
                      . ' readers — deleting the row cannot change behaviour. Idempotent.',
            'button' => 'Remove ccli_validation_enabled Setting',
        ],
        /* Pending while the row STILL EXISTS; applied once it is gone — the
           inverse polarity of the seeding migrations, mirroring the DROP cards.
           Detects real completion from live data (rule #19), never static-true,
           and self-clears after a successful run. A fresh install passes
           trivially because schema.sql no longer seeds the row. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT 1 FROM tblAppSettings WHERE SettingKey = 'ccli_validation_enabled' LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();
            return $row !== null;   /* row present → still pending */
        })($db),
    ],

    /* ----------------------------------------------------------------------
     * X6 / #1685 — reword the ads_* seed descriptions as RESERVED.
     * These tblAppSettings rows described toggles that no code in this repo
     * has ever read (orphan inventory §6.2) — the same species of doc-vs-code
     * lie #1668 fixed for ccli_validation_enabled, except these describe a
     * plausible FUTURE feature rather than an actively misleading security
     * switch, so the remediation plan's default is REWORD, not delete.
     * schema.sql's INSERT IGNORE seed already carries the corrected text for
     * fresh installs; only a migration reaches the Description column on an
     * existing row. Never touches SettingValue — nothing here can alter
     * behaviour. Not `manual`: safe inside "Apply all pending".
     *
     * NARROWED (#947/#340): this card ORIGINALLY covered six rows, including
     * the three captcha_* rows. Those are now a REAL, server-verified control
     * (includes/captcha.php) and are un-reserved by the separate
     * 'wire-captcha-settings' card below — so this one keeps only the three
     * ads_* rows. The two never touch the same rows.
     * -------------------------------------------------------------------- */
    'fix-captcha-ads-descriptions' => [
        'script' => 'migrate-fix-captcha-ads-descriptions.php',
        'card' => [
            'title'  => 'Reword ads seed descriptions (#1685)',
            'body'   => 'Rewords the <code>Description</code> of three'
                      . ' <code>tblAppSettings</code> rows — <code>ads_enabled</code>,'
                      . ' <code>ads_provider</code>, <code>ads_publisher_id</code> — to say'
                      . ' plainly that nothing reads them yet, instead of describing an'
                      . ' advertisement feature that does not exist in this codebase. Only'
                      . ' the description text changes; operator-set values are untouched.'
                      . ' Idempotent. (The captcha_* rows this card once also covered are'
                      . ' now wired — see "Wire CAPTCHA settings" below.)',
            'button' => 'Reword Ads Descriptions',
        ],
        /* Multi-row probe (rule #19 discipline applied to a data migration —
           not just DDL): pending while ANY of the three rows still carries
           text that is not the reworded RESERVED text, so a partial run never
           shows the card green. A fresh install passes trivially because
           schema.sql already seeds the corrected text; a very old install
           missing one of the rows entirely also can't block "applied" — a
           missing row has nothing misleading to reword. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $keys = ['ads_enabled', 'ads_provider', 'ads_publisher_id'];
            $placeholders = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $db->prepare(
                "SELECT COUNT(*) AS c FROM tblAppSettings"
                . " WHERE SettingKey IN ({$placeholders})"
                . " AND Description NOT LIKE 'RESERVED —%'"
            );
            $stmt->bind_param(str_repeat('s', count($keys)), ...$keys);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return ((int)($row['c'] ?? 0)) > 0;   /* any non-reworded row → still pending */
        })($db),
    ],

    /* ----------------------------------------------------------------------
     * #947/#340 — wire the CAPTCHA settings. The three captcha_* rows became a
     * REAL, server-verified control (includes/captcha.php, the account-security
     * pack), so this migration:
     *   (a) INSERT IGNOREs the new captcha_enabled_forms CSV row (seed '' =
     *       nothing gated — a growable vocabulary as a CSV, no ENUM/SET, no DDL
     *       — rule #20), and
     *   (b) un-reserves the three captcha_* descriptions (from the old
     *       "RESERVED — not wired yet (#1685)" text to describe the real
     *       wiring). The sibling 'fix-captcha-ads-descriptions' above was
     *       narrowed to ads_* in the same change, so the two never fight.
     * Purely additive + a description reword — dormant end to end (no form is
     * gated until an admin configures a provider AND ticks a form). Never
     * touches an operator-set SettingValue. Not `manual`: safe inside "Apply
     * all pending".
     * -------------------------------------------------------------------- */
    'wire-captcha-settings' => [
        'script' => 'migrate-wire-captcha-settings.php',
        'card' => [
            'title'  => 'Wire CAPTCHA settings (#947/#340)',
            'body'   => 'Adds the <code>captcha_enabled_forms</code> setting (CSV of forms'
                      . ' the human-check guards; empty = none) and un-reserves the'
                      . ' <code>captcha_provider</code> / <code>captcha_site_key</code> /'
                      . ' <code>captcha_secret_key</code> descriptions now that the CAPTCHA'
                      . ' control is real (includes/captcha.php — Turnstile / hCaptcha /'
                      . ' reCAPTCHA v2). Additive + a description reword; the feature stays'
                      . ' fully dormant until a provider + both keys are configured and a'
                      . ' form is ticked on /manage/configuration. Idempotent.',
            'button' => 'Wire CAPTCHA Settings',
        ],
        /* Multi-object OR-probe (rule #19): pending while EITHER the new row is
           absent OR captcha_provider still carries the old RESERVED text — so a
           partial apply (row inserted but the reword failed, or vice versa)
           never shows the card green. A fresh install passes trivially
           (schema.sql seeds both the row and the wired text). */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $rowMissing = (function (\mysqli $db): bool {
                $stmt = $db->prepare(
                    "SELECT COUNT(*) AS c FROM tblAppSettings WHERE SettingKey = 'captcha_enabled_forms'"
                );
                $stmt->execute();
                $r = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                return ((int)($r['c'] ?? 0)) === 0;
            })($db);
            $stillReserved = (function (\mysqli $db): bool {
                $stmt = $db->prepare(
                    "SELECT COUNT(*) AS c FROM tblAppSettings"
                    . " WHERE SettingKey = 'captcha_provider'"
                    . " AND Description LIKE 'RESERVED —%'"
                );
                $stmt->execute();
                $r = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                return ((int)($r['c'] ?? 0)) > 0;
            })($db);
            return $rowMissing || $stillReserved;   /* either half incomplete → still pending */
        })($db),
    ],

    /* ----------------------------------------------------------------------
     * #947/#340 outage fallback — the two settings rows behind the CAPTCHA
     * provider-outage grace window. ZERO DDL (rule #20: a growable form
     * vocabulary is a CSV in a settings row, never an ENUM column), and the
     * code reads both with safe getAppSetting() defaults, so this card is
     * HYGIENE — description text + schema.sql parity — not correctness. An
     * install that never runs it behaves identically.
     * -------------------------------------------------------------------- */
    'captcha-outage-settings' => [
        'script' => 'migrate-captcha-outage-settings.php',
        'card' => [
            'title'  => 'CAPTCHA outage fallback settings (#947/#340)',
            'body'   => 'Seeds two <code>tblAppSettings</code> rows used by the CAPTCHA'
                      . ' provider-outage grace window: <code>captcha_outage_strict_forms</code>'
                      . ' (CSV of forms that must keep failing closed even during a'
                      . ' server-verified outage — seeded <em>empty</em>, so every gated form'
                      . ' instead falls back to the ordinary rate-limit / honeypot floor rather'
                      . ' than locking users out) and <code>captcha_health_state</code> (the'
                      . ' machine-written JSON record of what this server last observed about'
                      . ' the provider). Additive, idempotent, no schema change; the feature'
                      . ' stays dormant until a provider is configured.',
            'button' => 'Seed CAPTCHA Outage Settings',
        ],
        /* Multi-object AND-probe (rule #19): pending while EITHER row is
           missing, so a partial apply never shows the card green. Reads the
           live table — never a `=> true` stub, which would make the pending
           counter impossible to drive to zero. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT COUNT(*) AS c FROM tblAppSettings"
                . " WHERE SettingKey IN ('captcha_outage_strict_forms', 'captcha_health_state')"
            );
            $stmt->execute();
            $r = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return ((int)($r['c'] ?? 0)) < 2;   /* fewer than both → still pending */
        })($db),
    ],

    /* ----------------------------------------------------------------------
     * #1661 — setlist tombstones + optional expiry. The storage half of sync
     * protocol 2: deletion becomes something a client SAYS (a tombstone row)
     * rather than something the server INFERS from a setlist being absent
     * from a payload — the inference that made a truncated payload look like
     * a mass deletion (#1649). The 50-setlist cap goes away in the same
     * change; over-size bodies are REJECTED (413), never silently clipped.
     *
     * Additive and dormant-safe: every reader is existence-gated
     * (userSyncTombstonesReady() / userSyncExpiryReady() in
     * includes/user_sync.php), so an install that has not run this card keeps
     * exactly today's behaviour instead of throwing under STRICT (#1228).
     * -------------------------------------------------------------------- */
    'setlist-tombstones' => [
        'script' => 'migrate-setlist-tombstones.php',
        'card' => [
            'title'  => 'Setlist tombstones + optional expiry (#1661)',
            'body'   => 'Creates <code>tblUserSetlistTombstones</code> (an explicit, permanent'
                      . ' record that a set list was deleted — so a deletion can never again be'
                      . ' inferred from a truncated sync payload, #1649) and adds the optional'
                      . ' <code>tblUserSetlists.ExpiresAt</code> column (<code>NULL</code> ='
                      . ' never expires, which is what every existing row gets, so no set list'
                      . ' changes behaviour). An expiry that passes is converted server-side'
                      . ' into a tombstone with <code>Reason=\'expired\'</code>, so expiry and'
                      . ' deletion propagate through one mechanism. Until this card is applied'
                      . ' the sync path is existence-gated and behaves exactly as before —'
                      . ' native app sync is unaffected either way. Additive, idempotent — safe'
                      . ' to re-run.',
            'button' => 'Run Setlist Tombstones Migration',
        ],
        /* Multi-object OR-probe (rule #19): the migration creates a table AND
           alters another, so a partial apply (connection lost between the two)
           must NOT show the card green — otherwise "Apply all pending" would
           skip the half that never ran, and the expiry gate would sit
           permanently false with nothing indicating why. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblUserSetlistTombstones')
            || !_migProbe_columnExists($db, 'tblUserSetlists', 'ExpiresAt'),
    ],

    /* ---- #301 / #1671 F4 — set-list service plans (template slots) -------------
       Adds tblUserSetlists.SlotsJson, the storage half that #1671 Batch 8 found
       missing: tblSetlistTemplates has stored a template's SlotsJson since #301,
       but user_setlists_sync had nowhere to keep the plan once a template was
       applied, so slots round-tripped and came back GONE for signed-in users.
       ONE column, ONE object, so the probe is a single columnExists — a
       multi-object OR-probe would be dishonest here (rule #19 asks for one only
       when a partial apply is possible). */
    'setlist-slots' => [
        'script' => 'migrate-setlist-slots.php',
        'card' => [
            'title'  => 'Set-list service plans (#301)',
            'body'   => 'Adds the optional <code>tblUserSetlists.SlotsJson</code> column so a'
                      . ' set list can remember the service-order plan it was built from'
                      . ' (<code>{templateId, templateName, slots[]}</code>). Without it,'
                      . ' applying a set-list <em>template</em> produced slots that the very'
                      . ' next sync silently discarded — the reason the template UI was'
                      . ' deliberately not built in the #1671 Batch-8 pass. <code>NULL</code> ='
                      . ' no plan, which is what every existing set list gets, so applying'
                      . ' this changes the behaviour of zero existing rows. Until it is'
                      . ' applied the sync path is existence-gated and behaves exactly as'
                      . ' before. Additive, idempotent — safe to re-run.',
            'button' => 'Run Set-list Service Plans Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblUserSetlists', 'SlotsJson'),
    ],

    /* ---- #1698 — account lifecycle: disabled vs deleted ------------------------
       Adds tblUsers.Status + tblUsers.StatusChangedAt + idx_Status. `IsActive`
       remains THE lock on every authenticated path (getAuthenticatedUser() filters
       IsActive = 1, and manage/includes/auth.php has thirteen more enforcement
       points); Status exists ONLY to distinguish a reversible DISABLE from an
       irreversible anonymised-tombstone ERASE.

       THREE objects, so a THREE-clause OR-probe (rule #19). The migration applies
       them as three separate guarded statements precisely so a dropped connection
       leaves a partial state — and a partial apply must NOT show the card green,
       or "Apply all pending" skips the half that never ran while
       userStatusColumnReady() sits true and the erasure core writes a Status the
       index cannot serve. */
    'user-account-status' => [
        'script' => 'migrate-user-account-status.php',
        'card' => [
            'title'  => 'Account lifecycle status (#1698)',
            'body'   => 'Adds <code>tblUsers.Status</code> (<code>active | disabled | deleted</code>)'
                      . ' + <code>StatusChangedAt</code> + an index, so a <strong>disabled</strong>'
                      . ' account (switched off, fully reversible) is distinguishable from an'
                      . ' <strong>erased</strong> one (anonymised tombstone). Existing'
                      . ' <code>IsActive = 0</code> rows are backfilled to <code>disabled</code>,'
                      . ' which is what they are. Adds no new lock — <code>IsActive</code> is still'
                      . ' what every auth path checks — so applying this changes the behaviour of'
                      . ' zero existing accounts. Until it is applied every reader is'
                      . ' existence-gated and falls back to <code>IsActive</code>, and account'
                      . ' <em>erasure</em> deliberately REFUSES rather than falling back to the old'
                      . ' irreversible hard delete. Additive, idempotent — safe to re-run.',
            'button' => 'Run Account Lifecycle Status Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblUsers', 'Status')
            || !_migProbe_columnExists($db, 'tblUsers', 'StatusChangedAt')
            || !_migProbe_indexExists($db, 'tblUsers', 'idx_Status'),
    ],

    /* ---- #1613 — DROP tblSongChords (DESTRUCTIVE, manual + gated) ---------------
       tblSongChords (#299) has zero PHP/JS references — chord notation now lives
       per-line on tblLyricLines.ChordsJson (rule #21/#25 of .claude/CLAUDE.md). The only
       two places that ever modelled a positioned-chord pair were this table and the now-
       deleted js/utils/transpose.js (#1612); both were dead code with no callers.
       Registered manual + confirm=1-gated (mirrors drop-legacy-tables.php / the #1235 P4/C6
       JSON-column drop) so a routine "Apply all pending" can never trigger it. The real
       safety is in the script itself: it REFUSES to drop unless the live table is
       verifiably EMPTY, independent of confirm — this codebase's zero-reference analysis
       can't see the live DB, so a non-zero row count on some install is a hard stop rather
       than silent data loss. */
    'drop-song-chords' => [
        'script' => 'migrate-drop-song-chords.php',
        /* #1613 — DESTRUCTIVE + manual-only: EXCLUDED from "Apply all" (both the JS bulk
           runner and the no-JS apply-all loop) and from the pending counter; the single run
           still requires confirm=1. setup-database.php honours `manual` in $migrationManual. */
        'manual' => true,
        'card' => [
            'title'  => '⚠ Drop unused tblSongChords (#1613)',
            'body'   => 'DESTRUCTIVE — drops <code>tblSongChords</code> (#299), which has zero'
                      . ' PHP/JS references; chord notation now lives per-line on'
                      . ' <code>tblLyricLines.ChordsJson</code>. REFUSES to drop unless the live'
                      . ' table is verifiably EMPTY (checked independent of confirmation), so an'
                      . ' unexpected row on this install is a hard stop rather than silent data'
                      . ' loss. Idempotent — once the table is gone the migration is a no-op.',
            'button' => 'Drop tblSongChords (gated)',
        ],
        /* Pending while the table STILL EXISTS (inverse of the ADD migrations above,
           mirrors drop-songbook-name's polarity): a DROP is "applied" once the table is
           gone, so the probe self-clears after a successful run. Detects real completion —
           never a hardcoded static-true. */
        'probe' => static fn(\mysqli $db) => _migProbe_tableExists($db, 'tblSongChords'),
    ],

    'drop-user-preferences' => [
        'script' => 'migrate-drop-user-preferences.php',
        /* #1671 F5 — DESTRUCTIVE + manual-only: EXCLUDED from "Apply all" (both the JS bulk
           runner and the no-JS apply-all loop) and from the pending counter; the single run
           still requires confirm=1. Same convention as drop-song-chords / C6 above —
           setup-database.php honours `manual` in $migrationManual. */
        'manual' => true,
        'card' => [
            'title'  => '⚠ Drop superseded tblUserPreferences (#1671 F5)',
            'body'   => 'DESTRUCTIVE — drops <code>tblUserPreferences</code> (#310), an'
                      . ' un-namespaced duplicate of <code>tblUsers.Settings</code>. Its only two'
                      . ' endpoints (<code>user_preferences</code>,'
                      . ' <code>user_preferences_sync</code>) had no caller anywhere in the tree'
                      . ' and were removed; preference sync now lives solely on'
                      . ' <code>action=user_settings</code>, which gained a namespaced write'
                      . ' contract so a second product can share the row. REFUSES to drop unless'
                      . ' the live table is verifiably EMPTY (checked independent of'
                      . ' confirmation), so a row written by an out-of-repo caller is a hard stop'
                      . ' rather than silent data loss. Idempotent — a no-op once the table is'
                      . ' gone.',
            'button' => 'Drop tblUserPreferences (gated)',
        ],
        /* Pending while the table STILL EXISTS — a DROP is "applied" once the table is gone,
           so the probe self-clears after a successful run (the same inverted polarity as
           drop-song-chords). Reads the live schema; never a hardcoded static-true. */
        'probe' => static fn(\mysqli $db) => _migProbe_tableExists($db, 'tblUserPreferences'),
    ],

    /* ----------------------------------------------------------------------
     * #1590 — entitlement truth-up: clear the three stale saved overrides.
     *
     * Nine entitlement checkboxes on /manage/entitlements were decorative —
     * nothing anywhere called userHasEntitlement() with them, so an operator's
     * tick changed nothing, silently. Batch 6 wired them all, with defaults
     * chosen to equal the raw role gates they replace, so that nothing changes
     * until an operator deliberately overrides.
     *
     * That equality holds for the SHIPPED defaults. It does not hold for a
     * saved override — and `saveEntitlementOverrides()` writes the entire map,
     * every key, on every save, so an install where the page has ever been
     * saved carries an explicit stored value for all of them. For the three
     * keys whose default had to move to match reality, that stale stored value
     * would start being obeyed the moment the checks went live and would take
     * away abilities curators use today. This clears exactly those three.
     *
     * Data-only: no DDL, so nothing to mirror into schema.sql beyond the
     * sentinel seed (which is there so a fresh install — which has no stale
     * override by construction — shows the card already applied).
     * -------------------------------------------------------------------- */
    'entitlement-truthup' => [
        'script' => 'migrate-entitlement-truthup.php',
        'card' => [
            'title'  => 'Entitlement truth-up — clear stale overrides (#1590)',
            'body'   => 'Nine permission checkboxes on <code>/manage/entitlements</code> were'
                      . ' decorative — nothing read them, so ticking or unticking one changed'
                      . ' nothing. They are now enforced. This clears the three saved overrides'
                      . ' whose stored value no longer means what it did —'
                      . ' <code>delete_songs</code>, <code>bulk_edit_songs</code> and'
                      . ' <code>run_db_backup</code> — so they fall back to the corrected'
                      . ' shipped defaults instead of silently removing access curators have'
                      . ' today. Every other saved permission is left untouched. Idempotent;'
                      . ' a no-op on an install that has never saved that page.',
            'button' => 'Clear stale entitlement overrides',
        ],
        /* Sentinel probe, deliberately NOT "are the three keys absent?".
           Re-saving /manage/entitlements legitimately writes all three keys back,
           so a key-absence probe would flip this card from applied to pending for
           the rest of time — the "pending counter can never reach zero" failure
           rule #19 exists to prevent. The sentinel records that the one-off prune
           HAPPENED, which is the thing that cannot un-happen. It is real evidence
           read from live data, never a hardcoded `static fn() => true`. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT 1 FROM tblAppSettings WHERE SettingKey = 'entitlement_truthup_applied' LIMIT 1"
            );
            $stmt->execute();
            $seen = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$seen;   /* no sentinel row → still pending */
        })($db),
    ],

    /* ---- #1695 (epic #1692 stage 3) — let the re-widened default take effect --
       A DATA-ONLY card: no DDL, no new object. It exists because widening
       `delete_songs` back to editor+ in PHP is a SILENT NO-OP on any install
       where /manage/entitlements has ever been saved — a stored override
       replaces the code default outright, and saveEntitlementOverrides() writes
       the whole map. Conditional by design: it prunes ONLY the exact stage-1
       interim value, because in the database that is byte-identical to a
       deliberate operator lockdown, and blanket-clearing would silently WIDEN a
       privilege on a site that had decided otherwise. */
    'delete-songs-rewiden' => [
        'script' => 'migrate-delete-songs-rewiden.php',
        'card' => [
            'title'  => 'Re-widen song deletion to curators (#1695)',
            'body'   => 'Deleting a song is now recoverable (#1694), so <code>delete_songs</code>'
                      . ' returns to editor+ — the interim admin-only restriction existed only'
                      . ' because deletion used to be permanent. The permissions screen stores its'
                      . ' own copy of every rule, and a stored copy beats the shipped default, so'
                      . ' this clears the remembered interim value. <strong>Only</strong> if it is'
                      . ' exactly the value we shipped: a deliberate lockdown you chose yourself'
                      . ' is preserved untouched. Idempotent; a no-op on an install that has never'
                      . ' saved that page.',
            'button' => 'Apply the re-widened delete permission',
        ],
        /* Sentinel probe, for the same reason as #1590's: re-saving
           /manage/entitlements legitimately writes the key back, so a
           key-absence probe would flip this card pending again forever (rule
           #19's un-reachable-zero failure). The sentinel records that the
           one-off prune HAPPENED — real evidence from live data, never a
           hardcoded `static fn() => true`. */
        'probe' => static fn(\mysqli $db) => (function (\mysqli $db): bool {
            $stmt = $db->prepare(
                "SELECT 1 FROM tblAppSettings WHERE SettingKey = 'delete_songs_rewiden_applied' LIMIT 1"
            );
            $stmt->execute();
            $seen = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$seen;   /* no sentinel row → still pending */
        })($db),
    ],

    /* ---- #1694 (epic #1692) — song soft delete -------------------------------
       Five columns + one index + one FK on tblSongs so a "deleted" song is
       HIDDEN and restorable instead of gone: 38 of the 41 FKs referencing
       tblSongs(SongId) CASCADE, so the old hard delete destroyed components,
       lyric lines, credits, media, tags and the whole revision history in one
       irreversible stroke. Additive and DORMANT — nothing reads the columns
       until the #1694 read-path sweep + write cores land, so applying this
       card changes the behaviour of zero existing reads (rule #20 one-pass).

       The card also redefines the three SongCount triggers (#793) so the
       cached per-songbook count means VISIBLE songs (owner decision D1a) —
       but the triggers are deliberately NOT in this probe: they are
       host-optional (shared hosts deny CREATE TRIGGER, #815), so a
       trigger-presence clause would pin this card pending forever on exactly
       the hosts the friendly-skip path exists for. #793's own card already
       owns trigger pendency via its sentinel. */
    'pd-confirmation' => [
        'script' => 'migrate-pd-confirmation.php',
        'card' => [
            'title'  => 'Public-domain confirmation (#2280)',
            'body'   => 'Adds <code>LyricsPdConfirmedAt/By</code> and <code>MusicPdConfirmedAt/By</code>'
                      . ' to <code>tblSongs</code> (who confirmed a song is public domain, and when),'
                      . ' an <code>idx_Songs_PdServe</code> index and two attribution FKs. Dormant until'
                      . ' the public-domain rule is switched on. Nothing is auto-confirmed. Idempotent.',
            'button' => 'Run Public-domain Confirmation Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblSongs', 'LyricsPdConfirmedAt')
            || !_migProbe_columnExists($db, 'tblSongs', 'LyricsPdConfirmedBy')
            || !_migProbe_columnExists($db, 'tblSongs', 'MusicPdConfirmedAt')
            || !_migProbe_columnExists($db, 'tblSongs', 'MusicPdConfirmedBy')
            || !_migProbe_indexExists($db, 'tblSongs', 'idx_Songs_PdServe')
            || !_migProbe_constraintExists($db, 'tblSongs', 'fk_Songs_LyricsPdConfirmedBy')
            || !_migProbe_constraintExists($db, 'tblSongs', 'fk_Songs_MusicPdConfirmedBy'),
    ],
    'song-soft-delete' => [
        'script' => 'migrate-song-soft-delete.php',
        'card' => [
            'title'  => 'Song soft delete (#1694)',
            'body'   => 'Adds the soft-delete columns to <code>tblSongs</code>'
                      . ' (<code>IsDeleted</code>, <code>DeletedAt</code>, <code>DeletedBy</code>,'
                      . ' <code>DeletedReason</code>, <code>DeleteNote</code>) plus the'
                      . ' <code>idx_IsDeleted</code> index and the <code>fk_Songs_DeletedBy</code>'
                      . ' attribution FK, so deleting a song hides it (restorable from the'
                      . ' forthcoming <code>/manage/deleted-songs</code>) instead of cascading away'
                      . ' its components, credits, media and revision history. Also redefines the'
                      . ' SongCount triggers (#793) to count visible songs only, with the same'
                      . ' friendly skip on trigger-denied hosts. Additive and dormant until the'
                      . ' #1694 read/write sweep ships. Idempotent — safe to re-run.',
            'button' => 'Run Song Soft Delete Migration',
        ],
        /* Multi-object OR-probe (rule #19): SEVEN separately-guarded objects,
           so a partial apply (connection dropped between ALTERs) must never
           show the card green — "Apply all pending" would otherwise skip the
           half that never ran while songSoftDeleteReady() (which requires all
           five columns in lockstep) sits false with nothing indicating why. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblSongs', 'IsDeleted')
            || !_migProbe_columnExists($db, 'tblSongs', 'DeletedAt')
            || !_migProbe_columnExists($db, 'tblSongs', 'DeletedBy')
            || !_migProbe_columnExists($db, 'tblSongs', 'DeletedReason')
            || !_migProbe_columnExists($db, 'tblSongs', 'DeleteNote')
            || !_migProbe_indexExists($db, 'tblSongs', 'idx_IsDeleted')
            || !_migProbe_constraintExists($db, 'tblSongs', 'fk_Songs_DeletedBy'),
    ],

    /* ---- #1725/#1727 — MWBM-IntAppsAPI gateway sync cache ---------------
       ONE dormant table. Nothing in the tree reads or writes it until the
       client module (includes/intapps_client.php, a later commit in this
       same batch) ships AND an admin lists the current channel in
       tblAppSettings.intappsapi_enabled_channels — so applying this card
       changes the behaviour of zero existing reads (rule #20 one-pass:
       Scope/Channel/AppSlug are all reserved-multiplicity columns baked in
       up front, so a second scope, a per-channel gateway app, or a second
       registered app slug is a data change, never a second migration). See
       .claude/intappsapi-integration-plan.md §4 for the full design and
       .claude/wave4-prelaunch-plan.md §6 Block D for the pre-launch delta
       this card is part of. */
    'intapps-sync' => [
        'script' => 'migrate-add-intapps-sync.php',
        'card' => [
            'title'  => 'IntAppsAPI Gateway Sync Cache (#1725/#1727)',
            'body'   => 'Creates <code>tblIntAppsSync</code>, the local snapshot +'
                      . ' refresh-bookkeeping table for the MWBM-IntAppsAPI gateway'
                      . ' integration (server-proxied feature-flag kill switches).'
                      . ' Entirely dormant until an admin lists the current channel'
                      . ' in the IntAppsAPI card on <code>/manage/configuration</code>'
                      . ' — until then this card being applied or pending changes'
                      . ' nothing observable anywhere in the app. Idempotent — safe'
                      . ' to re-run.',
            'button' => 'Create IntApps Sync Table',
        ],
        /* Single-object probe (one CREATE TABLE, nothing else) — a real
           live-schema check, never a `true`-returning stub (rule #19). */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblIntAppsSync'),
    ],

    /* ----------------------------------------------------------------------
     * Epic #1741 D5 — comprehensive external/catalogue ID storage foundation
     * (media-identifiers-spec.md §4b taxonomy, §4c decisions A=c / B=yes).
     * Two additive/idempotent cards.
     *
     * (Corrected 2026-09-08: this said "nothing reads or writes either new
     * object yet — the P3 alias-URL resolver is what starts consuming
     * them". That was true when written and is not now — the P3 resolver
     * has since landed: includes/song_external_ids.php reads via
     * SELECT (lines 191, 220), writes via INSERT IGNORE (line 408) and
     * DELETE (line 385), used by identifier_resolve.php, api.php's
     * song_by_identifier and the lyrics-ingest song matcher. Left as a
     * correction rather than a silent reword, because this table now
     * holds real per-song identifiers, not an empty shell.)
     * -------------------------------------------------------------------- */
    'song-external-ids' => [
        'script' => 'migrate-song-external-ids.php',
        'card' => [
            'title'  => 'Song external IDs (#1741 D5)',
            'body'   => 'Creates <code>tblSongExternalIds</code>, a key/value'
                      . ' (SongId, IdType, IdValue) successor to the'
                      . ' one-column-per-provider <code>tblSongIdentityMap</code>'
                      . ' shape — absorbs the ~13 DSP + ~10 database + legacy'
                      . ' provider IDs (ISRC, Spotify, Apple Music, MusicBrainz,'
                      . ' Discogs, ICPN, …) at zero further ALTER cost per new'
                      . ' provider. The 4 existing <code>tblSongIdentityMap</code>'
                      . ' columns are untouched (grandfathered reads).'
                      . ' Idempotent — safe to re-run. (Corrected 2026-09-08: this'
                      . ' card used to say &ldquo;entirely dormant until the P3'
                      . ' alias-URL resolver lands&rdquo;. That was true when'
                      . ' written and is not now &mdash; that resolver has since'
                      . ' landed and this table holds real per-song identifiers,'
                      . ' read and written by <code>includes/song_external_ids.php</code>.'
                      . ' Left as a correction rather than a silent reword, because'
                      . ' this is no longer an empty table.)',
            'button' => 'Create Song External IDs Table',
        ],
        /* Single-object probe (one CREATE TABLE + its keys, all created in
           the same statement — nothing to partially apply), plus the two
           indexes as an extra guard so a hand-edited/truncated DDL on some
           future fork still shows pending rather than a false green. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblSongExternalIds')
            || !_migProbe_indexExists($db, 'tblSongExternalIds', 'uq_Song_Type_Value')
            || !_migProbe_indexExists($db, 'tblSongExternalIds', 'idx_Type_Value'),
    ],

    /* #1747 D5 backfill (owner-confirmed 2026-08-02) — data-only follow-up to
       'song-external-ids' immediately above. MUST be ordered after it: the
       backfill INSERTs into tblSongExternalIds, so the card is meaningless
       (and its own probe would read a missing table) until that table
       exists. Creates no schema object itself — see the script's own
       doc-block for why "no schema.sql change" is correct here, not an
       oversight. */
    'backfill-song-external-ids' => [
        'script' => 'migrate-backfill-song-external-ids.php',
        'card' => [
            'title'  => 'Backfill song external IDs (#1747 D5)',
            'body'   => 'Copies the existing data out of the grandfathered'
                      . ' <code>tblSongs.Isrc</code> column and'
                      . ' <code>tblSongIdentityMap</code>&rsquo;s four'
                      . ' recording-ID columns'
                      . ' (<code>MusicBrainzRecordingMBID</code> /'
                      . ' <code>SpotifyTrackId</code> / <code>GeniusTrackId</code> /'
                      . ' <code>IsrcCode</code>) into the new'
                      . ' <code>tblSongExternalIds</code> key/value store, so'
                      . ' the new table becomes the comprehensive single home'
                      . ' for recording IDs rather than starting empty next'
                      . ' to columns that already had data. The old columns'
                      . ' are left untouched (still readable) — this only'
                      . ' adds rows, never deletes or alters anything.'
                      . ' Idempotent — safe to re-run at any time; already-'
                      . 'present rows are silently skipped via'
                      . ' <code>INSERT IGNORE</code>. Requires the'
                      . ' &ldquo;Song external IDs&rdquo; card above to be'
                      . ' applied first.',
            'button' => 'Backfill Song External IDs',
        ],
        /* Real data-derived probe (rule #19 — never `=> true`): pending when
           the target table is missing entirely, OR when ANY grandfathered
           source value the backfill copies lacks its mirror row in
           tblSongExternalIds. It checks EVERY source the migration writes —
           tblSongs.Isrc plus all four tblSongIdentityMap columns (each to its
           own IdType) — rather than ISRC alone: an install could one day
           (post the #1010 iLyricsDB merge) carry a MusicBrainz/Spotify/Genius
           value with no ISRC anywhere, and an ISRC-only probe would then show
           a false "applied" green while that data sat un-mirrored. Checking
           all five sources keeps the probe a true completion detector with no
           false-green window, at negligible cost against the tiny/dormant
           tblSongIdentityMap. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblSongExternalIds')) return true;
            try {
                /* @deleted-visible: migration probe (#1694) — backfill
                   completeness is PHYSICAL; a hidden/soft-deleted song's ISRC
                   still needs its tblSongExternalIds mirror row so the link
                   is intact if that song is ever restored. Deliberately not
                   scoped to visible-only rows. */
                /* @disabled-visible: migration probe (#1765) — same physical
                   posture: a song in a publicly-disabled book still needs its
                   tblSongExternalIds mirror row, so the probe is not scoped to
                   visible-only rows. */
                $r = $db->query(
                    "SELECT 1 FROM tblSongs s
                      WHERE s.Isrc IS NOT NULL AND s.Isrc <> ''
                        AND NOT EXISTS (
                            SELECT 1 FROM tblSongExternalIds e
                             WHERE e.SongId = s.SongId AND e.IdType = 'isrc' AND e.IdValue = s.Isrc
                        )
                      LIMIT 1"
                );
                if ($r && $r->fetch_row() !== null) return true;

                if (_migProbe_tableExists($db, 'tblSongIdentityMap')) {
                    /* All four tblSongIdentityMap columns, each vs its own
                       IdType — one row un-mirrored on ANY of them = pending.
                       Column names + IdType literals are hardcoded PHP
                       constants (rule #5), never request input. */
                    $r2 = $db->query(
                        "SELECT 1 FROM tblSongIdentityMap m WHERE
                            (m.IsrcCode IS NOT NULL AND m.IsrcCode <> '' AND NOT EXISTS (
                                SELECT 1 FROM tblSongExternalIds e
                                 WHERE e.SongId = m.SongId AND e.IdType = 'isrc' AND e.IdValue = m.IsrcCode))
                         OR (m.MusicBrainzRecordingMBID IS NOT NULL AND m.MusicBrainzRecordingMBID <> '' AND NOT EXISTS (
                                SELECT 1 FROM tblSongExternalIds e
                                 WHERE e.SongId = m.SongId AND e.IdType = 'musicbrainz-recording' AND e.IdValue = m.MusicBrainzRecordingMBID))
                         OR (m.SpotifyTrackId IS NOT NULL AND m.SpotifyTrackId <> '' AND NOT EXISTS (
                                SELECT 1 FROM tblSongExternalIds e
                                 WHERE e.SongId = m.SongId AND e.IdType = 'spotify' AND e.IdValue = m.SpotifyTrackId))
                         OR (m.GeniusTrackId IS NOT NULL AND m.GeniusTrackId <> '' AND NOT EXISTS (
                                SELECT 1 FROM tblSongExternalIds e
                                 WHERE e.SongId = m.SongId AND e.IdType = 'genius' AND e.IdValue = m.GeniusTrackId))
                         LIMIT 1"
                    );
                    if ($r2 && $r2->fetch_row() !== null) return true;
                }
            } catch (\Throwable $e) {
                return true;
            }
            return false;
        },
    ],

    /* #1749 full unification (epic #1741) — the ONE cutover reconciliation
     * card: makes tblSongs.Isrc and tblSongExternalIds agree in BOTH
     * directions, once, for every song a pre-#1749 live edit or the P5d
     * mirror hadn't already kept in lockstep. See
     * appWeb/.sql/migrate-reconcile-isrc-denorm.php's own doc-block for the
     * two-step algorithm; this registry entry is rule #19's required single
     * point of truth (script/card/probe co-located, never four independently
     * hand-typed facts). */
    'reconcile-isrc-denorm' => [
        'script' => 'migrate-reconcile-isrc-denorm.php',
        'card' => [
            'title'  => 'Reconcile ISRC denorm ↔ external-ID store (#1749)',
            'body'   => 'One-shot cutover pass for the #1749 full unification:'
                      . ' <code>tblSongExternalIds</code> becomes the authority for'
                      . ' recording ISRCs and <code>tblSongs.Isrc</code> its'
                      . ' kept-in-sync projection. Re-mints the mirror row from any'
                      . ' column the pre-cutover era left drifted, then projects'
                      . ' store-only ISRCs into empty columns. Data-only (no DDL);'
                      . ' idempotent — safe to re-run; the probe doubles as a live'
                      . ' drift detector afterwards. Requires the two D5 cards above.',
            'button' => 'Reconcile ISRC Denorm',
        ],
        /* Real, data-derived probe (rule #19): pending when the store table is
           missing (chain not applied yet — the backfill probe's own posture), when
           any song carries >1 marker rows (§2.1 anomaly), or when any song's
           column disagrees with the ONE projection. The projection SQL is BUILT by
           songExternalIdIsrcProjectionSql() — never a second copy (rule #22). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblSongExternalIds')) return true;
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_external_ids.php';
            try {
                $r = $db->query(
                    "SELECT 1 FROM tblSongExternalIds e
                      WHERE e.IdType = 'isrc' AND e.SourceRef = 'tblSongs.Isrc'
                      GROUP BY e.SongId HAVING COUNT(*) > 1 LIMIT 1"
                );
                if ($r && $r->fetch_row() !== null) return true;
                /* @deleted-visible: migration probe (#1694) — reconcile
                   completeness is PHYSICAL, the SAME posture as the sibling
                   backfill probe a few hundred lines up: a hidden/soft-
                   deleted song's ISRC still needs its tblSongs.Isrc column
                   projected from the store correctly, so the value is right
                   the moment that song is ever restored. Deliberately not
                   scoped to visible-only rows. */
                /* @disabled-visible: migration probe (#1765) — same physical
                   posture: reconcile completeness spans songs in publicly-
                   disabled books too, so the probe is not scoped visible-only. */
                $r2 = $db->query(
                    'SELECT 1 FROM tblSongs s WHERE NOT (NULLIF(s.Isrc, \'\') <=> ('
                    . songExternalIdIsrcProjectionSql('s.SongId')
                    . ')) LIMIT 1'
                );
                if ($r2 && $r2->fetch_row() !== null) return true;
            } catch (\Throwable $e) {
                return true;
            }
            return false;
        },
    ],

    'work-bowi' => [
        'script' => 'migrate-work-bowi.php',
        'card' => [
            'title'  => 'Work BOWI identifier (#1741 D5)',
            'body'   => 'Adds <code>tblWorks.Bowi</code> (Best Open Work'
                      . ' Identifier, Luminate Data&rsquo;s open ISWC'
                      . ' alternative) + the <code>uq_bowi</code> unique key,'
                      . ' mirroring the existing <code>uq_iswc</code>/'
                      . '<code>uq_ccli</code> shape (NULL, not empty string,'
                      . ' so absent values coexist). Its own tiny migration'
                      . ' rather than folded into the already-committed'
                      . ' &ldquo;Works identity schema&rdquo; card above.'
                      . ' Additive, idempotent, dormant — safe to re-run.',
            'button' => 'Run Work BOWI Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until BOTH the column
           and its UNIQUE key exist. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblWorks', 'Bowi')
            || !_migProbe_indexExists($db, 'tblWorks', 'uq_bowi'),
    ],

    /* Commit 2 of 7 in the Songbook/Catalogue Enhancements epic (#1765,
     * .claude/songbook-catalogue-enhancements-plan.md). Dormant schema batch
     * — every default keeps today's behaviour byte-identical until the
     * commit 3 read-path sweep + commit 4 admin surfaces land. */
    'publication-metadata' => [
        'script' => 'migrate-publication-metadata.php',
        'card' => [
            'title'  => 'Publication Metadata + Google Books + Internet Archive multiplicity (#1765)',
            'body'   => 'Adds 12 dormant columns across the three publication'
                      . ' entities: <code>tblSongbooks.IsDisabled</code> /'
                      . ' <code>IsPublicDomain</code> / <code>OpenLibraryWorkId</code> /'
                      . ' <code>OpenLibraryEditionId</code>; <code>tblSongbookSeries.Isbn</code> /'
                      . ' <code>Issn</code> / <code>ArkId</code> / <code>OpenLibraryWorkId</code> /'
                      . ' <code>OpenLibraryEditionId</code>; <code>tblCatalogues.ArkId</code> /'
                      . ' <code>OpenLibraryWorkId</code> / <code>OpenLibraryEditionId</code>.'
                      . ' Also seeds a <code>google-books</code> row into'
                      . ' <code>tblExternalLinkTypes</code> + its URL patterns into'
                      . ' <code>tblExternalLinkPatterns</code> (upsert/guard, curator edits'
                      . ' never stomped), and closes out Feature 7 (Internet Archive'
                      . ' multiplicity): widens the existing <code>internet-archive</code>'
                      . ' link type to also apply to songs, then backfills any non-empty'
                      . ' <code>tblSongbooks.InternetArchiveUrl</code> into'
                      . ' <code>tblSongbookExternalLinks</code> (the legacy column is kept,'
                      . ' not dropped). Every new column defaults to 0/NULL and nothing'
                      . ' reads them yet — applying this card changes zero observable'
                      . ' behaviour on the running site. Idempotent — safe to re-run.',
            'button' => 'Run Publication Metadata Migration',
        ],
        /* 14-clause OR-probe (rule #19): the 12 new columns, plus 2
           table-conditioned seed clauses for the Google Books provider row
           and its first URL pattern. Never `=> true`.
           The two seed clauses are gated on their own table existing —
           mirrors the posture every other seed-only card in this family
           takes (e.g. 'external-links' probing !_migProbe_tableExists(...)
           for its own prerequisite): if tblExternalLinkTypes /
           tblExternalLinkPatterns are not yet on this install, the seed
           step is not this card's business to force, and the 12 column
           clauses alone still drive the card pending until the ALTERs
           land. Once the prerequisite table DOES exist and the seed row is
           genuinely missing, the corresponding clause fires and the card
           goes pending again until the migration (re-)applies it — exactly
           the same self-healing shape as 'backfill-songbook-links' above.
           Feature 7's two data steps (6a AppliesTo widen, 6b
           InternetArchiveUrl backfill) are deliberately NOT probed here:
           both are additive/idempotent data operations with no "this
           column is missing" signal of their own, and gating this card's
           pending state on live per-songbook backfill status would leave
           the card oscillating for as long as any curator's URL value sat
           un-backfilled rather than reflecting schema completion, which is
           what every other column-adding card in this registry measures. */
        'probe' => static function (\mysqli $db): bool {
            $columns = [
                ['tblSongbooks', 'IsDisabled'],
                ['tblSongbooks', 'IsPublicDomain'],
                ['tblSongbooks', 'OpenLibraryWorkId'],
                ['tblSongbooks', 'OpenLibraryEditionId'],
                ['tblSongbookSeries', 'Isbn'],
                ['tblSongbookSeries', 'Issn'],
                ['tblSongbookSeries', 'ArkId'],
                ['tblSongbookSeries', 'OpenLibraryWorkId'],
                ['tblSongbookSeries', 'OpenLibraryEditionId'],
                ['tblCatalogues', 'ArkId'],
                ['tblCatalogues', 'OpenLibraryWorkId'],
                ['tblCatalogues', 'OpenLibraryEditionId'],
            ];
            foreach ($columns as [$table, $col]) {
                if (!_migProbe_columnExists($db, $table, $col)) { return true; }
            }
            try {
                if (_migProbe_tableExists($db, 'tblExternalLinkTypes')) {
                    $slug = 'google-books';
                    $stmt = $db->prepare('SELECT 1 FROM tblExternalLinkTypes WHERE Slug = ? LIMIT 1');
                    $stmt->bind_param('s', $slug);
                    $stmt->execute();
                    $present = $stmt->get_result()->fetch_row() !== null;
                    $stmt->close();
                    if (!$present) { return true; }
                }
                if (_migProbe_tableExists($db, 'tblExternalLinkPatterns')
                    && _migProbe_tableExists($db, 'tblExternalLinkTypes')) {
                    $slug = 'google-books';
                    $stmt = $db->prepare(
                        'SELECT 1 FROM tblExternalLinkPatterns p
                           JOIN tblExternalLinkTypes t ON t.Id = p.LinkTypeId
                          WHERE t.Slug = ? LIMIT 1'
                    );
                    $stmt->bind_param('s', $slug);
                    $stmt->execute();
                    $present = $stmt->get_result()->fetch_row() !== null;
                    $stmt->close();
                    if (!$present) { return true; }
                }
            } catch (\Throwable $_e) {
                return false;
            }
            return false;
        },
    ],

    'gating-facts-licence-types' => [
        'script' => 'migrate-add-gating-facts-and-licence-types.php',
        'card' => [
            'title'  => 'Gating facts + licence-type registry (#1769 P1)',
            'body'   => 'One-pass additive-dormant batch (rule #20) for the'
                      . ' Model-2 access consolidation: creates'
                      . ' <code>tblLicenceTypes</code> (the #459 licence'
                      . ' vocabulary — seeds <code>ccli</code>/<code>mrl</code>/'
                      . '<code>ihymns_basic</code>/<code>ihymns_pro</code>/'
                      . '<code>custom</code> with coverage + tier conferral'
                      . ' declared), the per-song rights-requirement FACT columns'
                      . ' (<code>tblSongs.LyricsRightsLicenceKey</code> /'
                      . ' <code>MusicRightsLicenceKey</code>), the songbook'
                      . ' editor-default pair, the RESERVED arrangement-grain'
                      . ' pair on <code>tblSongArrangements</code> (#1768 Q2),'
                      . ' and <code>tblGatingCapabilities.EnforceJson</code>;'
                      . ' seeds <code>feature_gating_rules_enabled=0</code>'
                      . ' (deferred from P0). Idempotent;'
                      . ' INSERT IGNORE seeds never clobber curator edits. Safe'
                      . ' to re-run. Prerequisites: the #1066 iLyricsDB-alignment'
                      . ' card (tblSongArrangements) and the #1481 gating-registry'
                      . ' card (tblGatingCapabilities). (Corrected 2026-09-08: this'
                      . ' card used to say &ldquo;everything is DORMANT &mdash; nothing'
                      . ' reads any of it until #1769 P2&rdquo;. That was true when'
                      . ' written and is not now — #1769 P2 has since landed, and'
                      . ' <code>includes/licence_registry.php</code> reads'
                      . ' <code>tblLicenceTypes</code> for every licence-aware page'
                      . ' load. Left as a correction rather than a silent reword,'
                      . ' because a reviewer told this table is dormant would'
                      . ' underestimate the impact of changing it.)',
            'button' => 'Run Gating Facts + Licence Types Migration',
        ],
        /* Multi-object OR-probe (rule #19/#20): pending until EVERY schema
           object in the batch exists AND both data legs are seeded — a partial
           apply (an ALTER failed, or a prerequisite table was warn-skipped)
           never shows the card green. The data legs are probed as bound
           live-data reads, never a static true (CI test-migration-registry). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblLicenceTypes')
                || !_migProbe_columnExists($db, 'tblSongs', 'LyricsRightsLicenceKey')
                || !_migProbe_columnExists($db, 'tblSongs', 'MusicRightsLicenceKey')
                || !_migProbe_columnExists($db, 'tblSongbooks', 'DefaultLyricsRightsLicenceKey')
                || !_migProbe_columnExists($db, 'tblSongbooks', 'DefaultMusicRightsLicenceKey')
                || !_migProbe_columnExists($db, 'tblSongArrangements', 'MusicRightsStatus')
                || !_migProbe_columnExists($db, 'tblSongArrangements', 'MusicRightsLicenceKey')
                || !_migProbe_columnExists($db, 'tblGatingCapabilities', 'EnforceJson')) {
                return true;
            }
            $key  = 'mrl';
            $stmt = $db->prepare('SELECT 1 FROM tblLicenceTypes WHERE LicenceKey = ? LIMIT 1');
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $haveMrl = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            if (!$haveMrl) { return true; }
            $key  = 'feature_gating_rules_enabled';
            $stmt = $db->prepare('SELECT 1 FROM tblAppSettings WHERE SettingKey = ? LIMIT 1');
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $haveFlag = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$haveFlag;
        },
    ],

    'derive-rights-facts' => [
        'script' => 'migrate-derive-rights-facts.php',
        'card' => [
            'title'  => 'Derive rights facts from restrictions (#1769 P4)',
            'body'   => 'DM-2 — one-shot, fill-NULL-only pass that copies each'
                      . ' song&rsquo;s existing <code>require_licence</code>'
                      . ' restriction (the licence key in'
                      . ' <code>tblContentRestrictions.TargetId</code>) into the'
                      . ' matching Model-2 per-song FACT column'
                      . ' (<code>tblSongs.LyricsRightsLicenceKey</code> /'
                      . ' <code>MusicRightsLicenceKey</code>), so the new resolver'
                      . ' reads exactly what the old restriction rows implied.'
                      . ' Which column a licence maps to is decided by the ONE'
                      . ' shared fold <code>rightsFactColumnForLicence()</code>'
                      . ' (lyrics coverage &rarr; lyrics column, music &rarr;'
                      . ' music; plan-conferral / audio-only &rarr; no fact,'
                      . ' reported). NEVER overwrites a fact a curator already'
                      . ' set. Data-only (no DDL); idempotent — safe to re-run;'
                      . ' the probe doubles as a live drift detector. DORMANT:'
                      . ' the derived fact enforces nothing until #1769 P6.'
                      . ' Recovery: <code>revert-derive-rights-facts.php</code>'
                      . ' (CLI). Requires the &ldquo;Gating facts + licence-type'
                      . ' registry&rdquo; card above.',
            'button' => 'Derive Rights Facts',
        ],
        /* Data-derived drift-detecting probe (rule #19; the reconcile-isrc-denorm
           precedent). PENDING when: the P1 fact columns aren't live yet (stays
           pending until that prerequisite card runs — Apply-all orders it first),
           OR any song carries a require_licence restriction whose licence maps to
           a fact column that is still NULL (i.e. running the pass would fill
           something). APPLIED when there is no restriction store (nothing to
           derive) or every derivable fact is already set. The column choice comes
           from the SAME shared fold the migration uses, so probe + migration can
           never disagree (rule #22/#35). Any error → pending (safe direction). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblSongs', 'LyricsRightsLicenceKey')
                || !_migProbe_columnExists($db, 'tblSongs', 'MusicRightsLicenceKey')) {
                return true;
            }
            if (!_migProbe_tableExists($db, 'tblContentRestrictions')) {
                return false;   // no restriction store ⇒ nothing to derive ⇒ applied
            }
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'licence_registry.php';
            try {
                foreach (licenceTypesAll($db) as $key => $def) {
                    $col = rightsFactColumnForLicence($def['covers'] ?? null);
                    if ($col === null) { continue; }
                    /* $col is a hard-coded fact-column constant from the shared
                       fold (never input); $key is bound.
                       @deleted-visible: migration completeness probe (#1694) —
                       the reconcile-isrc precedent's exact posture. A hidden /
                       soft-deleted song with a require_licence restriction and a
                       NULL fact still needs deriving so the fact is correct the
                       moment it is ever restored; the pass is complete only when
                       NO song (visible or hidden) has an underivable NULL fact.
                       Deliberately not scoped to visible-only rows.
                       @disabled-visible: same posture for #1765 — a song in a
                       disabled songbook must also have its rights fact derived, so
                       this completeness probe must see disabled-book rows too. */
                    $stmt = $db->prepare(
                        "SELECT 1 FROM tblSongs s
                           JOIN tblContentRestrictions r
                             ON r.EntityType = 'song' AND r.EntityId = s.SongId
                            AND r.RestrictionType = 'require_licence' AND r.TargetId = ?
                          WHERE s.`{$col}` IS NULL LIMIT 1"
                    );
                    $stmt->bind_param('s', $key);
                    $stmt->execute();
                    $pending = $stmt->get_result()->fetch_row() !== null;
                    $stmt->close();
                    if ($pending) { return true; }
                }
            } catch (\Throwable $e) {
                return true;
            }
            return false;
        },
    ],

    'publishers-entity' => [
        'script' => 'migrate-publishers-entity.php',
        'card' => [
            'title'  => 'Publishers registry (#93)',
            'body'   => 'Creates <code>tblPublishers</code> (persons + companies,'
                      . ' with imprint / catalogue grouping via a self-FK),'
                      . ' <code>tblSongbookPublishers</code> (multi-publisher copyright'
                      . ' M:N), plus the forward-looking <code>tblPublisherAliases</code>'
                      . ' + <code>tblPublisherExternalLinks</code> (rule #20 one-pass'
                      . ' batch). Promotes the free-text <code>tblSongbooks.Publisher</code>'
                      . ' to a first-class registry; the free-text column is KEPT as a'
                      . ' JOIN-free denorm display mirror, so nothing existing breaks.'
                      . ' Backfills the registry from distinct Publisher strings + links'
                      . ' each book. Additive + idempotent — safe to re-run.',
            'button' => 'Run Publishers Migration',
        ],
        /* 4-clause OR-probe (rule #19): the four new tables. Never `=> true`.
           The backfill has no schema signal of its own (it is INSERT IGNORE
           against uq_Slug / uq_book_pub_role, self-healing on re-run), so —
           exactly like 'publication-metadata' above — the card measures schema
           completion (all four tables present), not per-row backfill status. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblPublishers')
            || !_migProbe_tableExists($db, 'tblSongbookPublishers')
            || !_migProbe_tableExists($db, 'tblPublisherAliases')
            || !_migProbe_tableExists($db, 'tblPublisherExternalLinks'),
    ],

    'copyright-holder-registry' => [
        'script' => 'migrate-copyright-holder-registry.php',
        'card' => [
            'title'  => 'Copyright Holder registry link (#1864)',
            'body'   => 'Adds <code>tblWorks.CopyrightHolderId</code> (+ <code>idx_CopyrightHolderId</code>'
                      . ' and the trailing <code>fk_Works_CopyrightHolder</code> FK) so the Works Copyright'
                      . ' Holder picker can link to a real <code>tblPublishers</code> row, plus the DORMANT'
                      . ' <code>tblSongs.CopyrightHolderId</code> sibling (+ index + FK) for the future'
                      . ' Editor2 song-level field (#1862) — one-pass batch, rule #20. Both'
                      . ' <code>CopyrightHolder</code> free-text columns are UNCHANGED and stay the'
                      . ' JOIN-free denorm display mirror. The FKs need <code>tblPublishers</code> to exist'
                      . ' first (run &ldquo;Publishers registry&rdquo; above if this card warns about it);'
                      . ' both columns apply regardless. No backfill — existing free-text holders resolve'
                      . ' lazily on next save. Additive, idempotent, dormant on tblSongs — safe to re-run.',
            'button' => 'Run Copyright Holder Registry Migration',
        ],
        /* Multi-object OR-probe (rule #19 — a partial apply never shows
           green). The FK clauses are conditioned on tblPublishers existing
           (the 'publication-metadata' idiom) so this card doesn't stay
           permanently pending on an install that deliberately hasn't run
           'publishers-entity' yet — the registry ORDER (this entry right
           after 'publishers-entity') is what resolves that for "Apply all
           pending". */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblWorks', 'CopyrightHolderId')
            || !_migProbe_columnExists($db, 'tblSongs', 'CopyrightHolderId')
            || !_migProbe_indexExists($db, 'tblWorks', 'idx_CopyrightHolderId')
            || !_migProbe_indexExists($db, 'tblSongs', 'idx_CopyrightHolderId')
            || (_migProbe_tableExists($db, 'tblPublishers')
                && (!_migProbe_constraintExists($db, 'tblWorks', 'fk_Works_CopyrightHolder')
                 || !_migProbe_constraintExists($db, 'tblSongs', 'fk_Songs_CopyrightHolder'))),
    ],

    'consolidate-org-licences' => [
        'script' => 'migrate-consolidate-org-licences.php',
        'card' => [
            'title'  => 'Consolidate org licences (#1769 P5)',
            'body'   => 'DM-1 — completes the org-licence consolidation into'
                      . ' <code>tblOrganisationLicences</code> that the shipped'
                      . ' &ldquo;Organisation licences (#640)&rdquo; card began.'
                      . ' That backfill carried LicenceType + LicenceNumber but'
                      . ' NOT the legacy <code>tblOrganisations.LicenceExpiresAt</code>;'
                      . ' this fill-NULL-only pass carries the expiry so the join'
                      . ' table is a genuine superset before any (deferred, gated)'
                      . ' legacy-column retire. It also consolidates any'
                      . ' hand-written org-scoped <code>tblContentLicences</code>'
                      . ' ghost rows (that table has no writer, so this is a'
                      . ' zero-row no-op on a normal install; a ghost that confers'
                      . ' a tier is REPORTED before migrating, since the tier'
                      . ' resolver would then see it). Verified no-op for'
                      . ' resolution (resolveEffectiveTier unions on LicenceType'
                      . ' only, never ExpiresAt). Data-only; idempotent — the'
                      . ' probe doubles as a drift detector. Recovery:'
                      . ' <code>revert-consolidate-org-licences.php</code> (CLI).'
                      . ' Requires the &ldquo;Organisation licences (#640)&rdquo; card.',
            'button' => 'Consolidate Org Licences',
        ],
        /* Data-derived drift-detecting probe (rule #19; reconcile-isrc-denorm
           precedent). PENDING when the join table is absent (prereq card not run
           — Apply-all orders it first), OR a legacy expiry is still uncarried, OR
           a hand-written org-scoped ghost is not yet in the join table. APPLIED
           otherwise. Any error → pending (safe). */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblOrganisationLicences')) { return true; }
            try {
                if (_migProbe_columnExists($db, 'tblOrganisations', 'LicenceExpiresAt')) {
                    $r = $db->query(
                        "SELECT 1 FROM tblOrganisationLicences ol
                           JOIN tblOrganisations o
                             ON o.Id = ol.OrganisationId AND ol.LicenceType = o.LicenceType
                          WHERE ol.ExpiresAt IS NULL
                            AND o.LicenceExpiresAt IS NOT NULL
                            AND o.LicenceType NOT IN ('none', '') LIMIT 1"
                    );
                    if ($r && $r->fetch_row() !== null) { return true; }
                }
                if (_migProbe_tableExists($db, 'tblContentLicences')) {
                    $r = $db->query(
                        "SELECT 1 FROM tblContentLicences cl
                          WHERE cl.OrgId IS NOT NULL AND cl.LicenceType NOT IN ('none', '')
                            AND NOT EXISTS (
                                SELECT 1 FROM tblOrganisationLicences ol
                                 WHERE ol.OrganisationId = cl.OrgId AND ol.LicenceType = cl.LicenceType
                            ) LIMIT 1"
                    );
                    if ($r && $r->fetch_row() !== null) { return true; }
                }
            } catch (\Throwable $e) {
                return true;
            }
            return false;
        },
    ],
    'reconcile-credit-name-bytes' => [
        'script' => 'migrate-reconcile-credit-name-bytes.php',
        'card' => [
            'title'  => 'Reconcile credit-name bytes (#1784)',
            'body'   => 'Clears the &ldquo;N people are credited but aren&rsquo;t'
                      . ' saved to the registry yet&rdquo; counter on Musicians /'
                      . ' Credit People when it is STUCK above zero (the weeks-old'
                      . ' &ldquo;Eddie James&rdquo; case). A song-credit row and its'
                      . ' registry row hold the SAME name spelled with different'
                      . ' invisible bytes (a trailing space, a non-breaking space),'
                      . ' so the list page — which links them by EXACT byte match —'
                      . ' never links them and the person shows &ldquo;In use&rdquo;'
                      . ' forever. This rewrites every legacy credit row to its'
                      . ' registry row&rsquo;s exact spelling (or normalises + auto-'
                      . 'registers a name with no registry row at all). New credits'
                      . ' never hit this — their bytes are trimmed at write time.'
                      . ' Identity-preserving: it can never merge two DISTINCT people'
                      . ' (a genuine registry duplicate is reported, not touched).'
                      . ' Data-only; idempotent — the probe doubles as a drift'
                      . ' detector.',
            'button' => 'Reconcile Credit-Name Bytes',
        ],
        /* Data-derived drift-detecting probe (rule #19/#35 — this SQL is the same
           definition the helper acts on and the banner counts). PENDING when any
           REAL cited name (TRIM(Name) <> '' — blank/whitespace-only rows are junk,
           not people, and are skipped in lockstep by the helper) has NO byte-exact
           registry row. BINARY forces bytewise comparison (the default collation
           is case- and trailing-space-insensitive, which is exactly what hides the
           mismatch). APPLIED otherwise. Any error (a credit table absent on a bare
           install) → not pending (safe — nothing to reconcile). */
        'probe' => static function (\mysqli $db): bool {
            try {
                $res = $db->query(
                    "SELECT 1 FROM (
                            SELECT Name FROM tblSongWriters
                            UNION ALL SELECT Name FROM tblSongComposers
                            UNION ALL SELECT Name FROM tblSongArrangers
                            UNION ALL SELECT Name FROM tblSongAdaptors
                            UNION ALL SELECT Name FROM tblSongTranslators
                         ) u
                        WHERE TRIM(u.Name) <> ''
                          AND NOT EXISTS (
                                SELECT 1 FROM tblMusicians p
                                 WHERE BINARY p.Name = BINARY u.Name
                          )
                        LIMIT 1"
                );
                $needs = $res && $res->fetch_row() !== null;
                if ($res) { $res->close(); }
                return $needs;
            } catch (\Throwable $e) {
                return false;
            }
        },
    ],

    'setlist-share-scope' => [
        'script' => 'migrate-setlist-share-scope.php',
        'card' => [
            'title'  => 'Set-list share links (#1791)',
            'body'   => 'Extends <code>tblSharedSetlists</code> for collab-by-link'
                      . ' set-list sharing — an EDIT-scope capability URL an owner can'
                      . ' hand out with no email invite and no recipient account.'
                      . ' Widens <code>ShareId</code> to VARCHAR(64) (legacy 8-hex view'
                      . ' links stay valid forever; new links are base64url capability'
                      . ' tokens) and adds <code>Scope</code> (view|edit, VARCHAR not'
                      . ' ENUM), <code>Label</code>, <code>RevokedAt</code>,'
                      . ' <code>ExpiresAt</code>, <code>LastUsedAt</code>,'
                      . ' <code>EditCount</code> + <code>idx_Expiry</code>. Also adds the'
                      . ' G3/G4 owner-decision columns: <code>ShowSharerName</code>'
                      . ' (opt-in "Shared by …" byline) and <code>EditAudience</code>'
                      . ' (anyone|authenticated, DEFAULT anyone) on'
                      . ' <code>tblSharedSetlists</code>, plus the G4-org policy layer'
                      . ' on <code>tblOrganisations</code>: <code>SetlistEditAudience</code>'
                      . ' + <code>EnforceSetlistEditAudience</code> (mirrors the #1770'
                      . ' idle-timeout org columns). Additive, idempotent, DORMANT —'
                      . ' every existing view link resolves byte-identically until the'
                      . ' token model (server C2/C3, client C4/C5) lands. Safe to re-run.',
            'button' => 'Run Set-list Share Links Migration',
        ],
        /* Multi-object OR-probe. PENDING until every capability column exists AND
           ShareId has been widened to >= 64 chars (the MODIFY keeps DATA_TYPE
           'varchar', so it's detected by WIDTH via _migProbe_columnCharLength,
           not type). The G3/G4/G4-org columns (ShowSharerName/EditAudience on
           tblSharedSetlists, SetlistEditAudience/EnforceSetlistEditAudience on
           tblOrganisations) re-pend an install that already ran the pre-G3/G4
           version of this card. APPLIED once all are present. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblSharedSetlists', 'Scope')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'Label')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'RevokedAt')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'ExpiresAt')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'LastUsedAt')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'EditCount')
            || _migProbe_columnCharLength($db, 'tblSharedSetlists', 'ShareId') < 64
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'ShowSharerName')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'EditAudience')
            || !_migProbe_columnExists($db, 'tblOrganisations', 'SetlistEditAudience')
            || !_migProbe_columnExists($db, 'tblOrganisations', 'EnforceSetlistEditAudience'),
    ],

    'live-follow-quick-capable' => [
        'script' => 'migrate-live-follow-quick-capable.php',
        'card' => [
            'title'  => 'Go Live: capable quick sessions (#1770)',
            'body'   => 'Adds leader-idle auto-close columns to <code>tblLiveFollowSessions</code>, '
                      . 'org idle-timeout override columns to <code>tblOrganisations</code>, and the '
                      . '<code>tblServiceDriverKeys</code> table for ProPresenter-class external drivers. '
                      . 'Additive, idempotent. Safe to re-run. (Corrected 2026-09-08: this card used '
                      . 'to say &ldquo;DORMANT &mdash; nothing reads or writes any of it until the '
                      . '#1770 server/client lands&rdquo;. That was true when written and is not now '
                      . '&mdash; that server/client has since landed, and <code>includes/service_driver_keys.php</code> '
                      . 'mints, looks up, touches, revokes and lists real driver keys. Left as a '
                      . 'correction rather than a silent reword, because an administrator now sees '
                      . 'live keys behind this card, not an empty table.)',
            'button' => 'Run Go Live Capability Migration',
        ],
        /* Multi-object OR-probe: PENDING until the new table AND all four
           columns exist. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblServiceDriverKeys')
            || !_migProbe_columnExists($db, 'tblLiveFollowSessions', 'LastLeaderSeenAt')
            || !_migProbe_columnExists($db, 'tblLiveFollowSessions', 'IdleTimeoutMins')
            || !_migProbe_columnExists($db, 'tblOrganisations', 'LiveIdleTimeoutMins')
            || !_migProbe_columnExists($db, 'tblOrganisations', 'EnforceIdleTimeout'),
    ],

    'musician-duplicates-dismissed' => [
        'script' => 'migrate-musician-duplicates-dismissed.php',
        'card' => [
            'title'  => 'Musicians: duplicate-review dismissals (#1785)',
            'body'   => 'Creates <code>tblMusicianDuplicatesDismissed</code> so "not the same '
                      . 'person" decisions on /manage/musician-duplicates persist. Idempotent.',
            'button' => 'Run Musician Duplicates Migration',
        ],
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblMusicianDuplicatesDismissed'),
    ],

    'ia-reconcile' => [
        'script' => 'migrate-ia-reconcile.php',
        'card' => [
            'title'  => 'Internet Archive OCR reconcile (#1766 Phase 1)',
            'body'   => 'Creates <code>tblIaFetchCache</code> (cached archive.org metadata +'
                      . ' OCR full-text fetches) and <code>tblIaImportCandidates</code>'
                      . ' (segmented OCR candidates + reconcile verdicts; dormant Phase-2'
                      . ' review vocabulary). Read-only audit bookkeeping — no song-content'
                      . ' tables are touched. Additive + idempotent — safe to re-run.',
            'button' => 'Run IA Reconcile Migration',
        ],
        /* Multi-object OR-probe (rule #19) — never `=> true`. tblIaImportCandidates
           is created SECOND in the migration script, so a half-applied run
           (first CREATE succeeded, second threw) correctly keeps the card pending. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblIaFetchCache')
            || !_migProbe_tableExists($db, 'tblIaImportCandidates'),
    ],

    'print-template-layouts' => [
        'script' => 'migrate-print-template-layouts.php',
        'card' => [
            'title'  => 'Print template custom layouts (#1767 remainder P1)',
            'body'   => 'Creates <code>tblPrintTemplateCustomLayout</code> (uploadable full-page'
                      . ' HTML "skins" a curator sanitises + saves per template/slot — only the'
                      . ' sanitised output is ever render-served) and adds the RESERVED DORMANT'
                      . ' <code>tblPrintTemplates.OrgId</code> column (org-default templates,'
                      . ' feature K). Schema-only — nothing in the live tree reads either object'
                      . ' yet; the sanitiser and upload UI land in later commits. Depends on the'
                      . ' <code>print-templates</code> (#1350) card. Additive + idempotent.',
            'button' => 'Run Print Template Layouts Migration',
        ],
        /* Multi-object OR-probe (rule #19) — never `=> true`. Either object landing
           independently (e.g. a partial re-run) correctly keeps the card pending
           until BOTH are present. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblPrintTemplateCustomLayout')
            || !_migProbe_columnExists($db, 'tblPrintTemplates', 'OrgId'),
    ],

    'organisation-logos' => [
        'script' => 'migrate-organisation-logos.php',
        'card' => [
            'title'  => 'Organisation Logos (#1830)',
            'body'   => 'Creates <code>tblOrganisationLogos</code> so a church can'
                      . ' upload its logo (mark, wordmark, combined) for printed'
                      . ' song sheets and future screens. Idempotent — safe to re-run.',
            'button' => 'Run Organisation Logos Migration',
        ],
        /* Single-object existence probe (real, never `=> true`) — rule #19. */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblOrganisationLogos'),
    ],

    'ilyrics-internal-ids' => [
        'script' => 'migrate-ilyrics-internal-ids.php',
        'card' => [
            'title'  => 'iLyrics Internal IDs (#1860)',
            'body'   => 'Creates <code>tblIlyricsIdSequence</code> (the per-entity-type'
                      . ' allocator for the sequential <code>IL*</code> internal ids,'
                      . ' seeded one row per entity family) and adds the'
                      . ' <code>IlId VARCHAR(16) NULL</code> column +'
                      . ' <code>uq_IlId</code> UNIQUE key to <code>tblSongs</code>,'
                      . ' <code>tblWorks</code>, <code>tblMusicians</code>,'
                      . ' <code>tblTunes</code>, <code>tblPublishers</code>,'
                      . ' <code>tblCatalogues</code>, <code>tblSongbooks</code> and'
                      . ' <code>tblSongMedia</code> (format <code>ILS0000012345</code> —'
                      . ' no separator, provably disjoint from the public'
                      . ' <code>MP-1008</code> SongId grammar). Additive, idempotent.'
                      . ' Safe to re-run. (Corrected 2026-09-08: this card used to say'
                      . ' &ldquo;DORMANT &mdash; nothing reads or mints any of it until'
                      . ' the Phase-2 backfill/mint lands&rdquo;. That was true when'
                      . ' written and is not now &mdash; that backfill/mint has since'
                      . ' landed, and every new songbook, publisher, musician and'
                      . ' imported song is minted a real <code>IL*</code> id on create.'
                      . ' Left as a correction rather than a silent reword, because these'
                      . ' columns now carry live ids, not empty placeholders.)',
            'button' => 'Run iLyrics Internal IDs Migration',
        ],
        /* Multi-object OR-probe (rule #19) — never `=> true`. PENDING until the
           allocator table AND every one of the eight IlId columns exist; the
           migration creates+seeds the table BEFORE the ALTERs, so any partial
           apply (including a failed seed) leaves at least one column absent and
           the card correctly stays pending. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblIlyricsIdSequence')
            || !_migProbe_columnExists($db, 'tblSongs', 'IlId')
            || !_migProbe_columnExists($db, 'tblWorks', 'IlId')
            || !_migProbe_columnExists($db, 'tblMusicians', 'IlId')
            || !_migProbe_columnExists($db, 'tblTunes', 'IlId')
            || !_migProbe_columnExists($db, 'tblPublishers', 'IlId')
            || !_migProbe_columnExists($db, 'tblCatalogues', 'IlId')
            || !_migProbe_columnExists($db, 'tblSongbooks', 'IlId')
            || !_migProbe_columnExists($db, 'tblSongMedia', 'IlId'),
    ],

    'work-identity-model' => [
        'script' => 'migrate-work-identity-model.php',
        'card' => [
            'title'  => 'Work identity model (#1860 Phase 3)',
            'body'   => 'Creates <code>tblWorkExternalIds</code> (extensible work-grain'
                      . ' external-ID overflow, table-wide <code>(IdType, IdValue)</code>'
                      . ' UNIQUE) and <code>tblWorkComponents</code> (medley composition'
                      . ' — a Work with its own CCLI CONTAINS independent constituent'
                      . ' Works, M:N, distinct from the <code>ParentWorkId</code> variant'
                      . ' hierarchy), and adds <code>tblSongComponents.SourceWorkId</code>'
                      . ' (nullable FK — per-section medley source provenance,'
                      . ' <code>ON DELETE SET NULL</code>). Requires <code>tblWorks</code>'
                      . ' — run &ldquo;Works&rdquo; above first if this card warns about'
                      . ' it. Additive, idempotent, safe to re-run. (Corrected 2026-09-08:'
                      . ' this card used to say &ldquo;DORMANT &mdash; nothing reads or'
                      . ' writes any of it&rdquo;. That was true when written and is not'
                      . ' now — the medley editor on /manage/works reads and writes'
                      . ' <code>tblWorkComponents</code> on every medley save. Left as a'
                      . ' correction rather than a silent reword, because this table now'
                      . ' holds real curator data and an administrator deciding whether to'
                      . ' run a destructive change here needs to know that.)',
            'button' => 'Run Work Identity Model Migration',
        ],
        /* Multi-object OR-probe (rule #19) — never `=> true`. Every object this
           script creates must exist before the card shows green; a partial apply
           (e.g. tables created but the SourceWorkId FK step failed) correctly
           stays pending. All FKs need tblWorks, so — like 'works-identity' — this
           stays pending on an install that hasn't run 'works' yet; registry ORDER
           resolves that for "Apply all pending". */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_tableExists($db, 'tblWorkExternalIds')
            || !_migProbe_tableExists($db, 'tblWorkComponents')
            || !_migProbe_columnExists($db, 'tblSongComponents', 'SourceWorkId')
            || !_migProbe_indexExists($db, 'tblSongComponents', 'idx_SourceWork')
            || !_migProbe_constraintExists($db, 'tblSongComponents', 'fk_Component_SourceWork'),
    ],

    'song-pd-from-year' => [
        'script' => 'migrate-song-pd-from-year.php',
        'card' => [
            'title'  => 'Public-domain suggestion (#1862)',
            'body'   => 'Adds <code>tblSongs.LyricsPdFromYear</code> / <code>MusicPdFromYear</code>'
                      . ' (the &ldquo;first year this part is suggested public domain under life+70&rdquo;'
                      . ' denorm the Editor2 metadata tab hints from) and backfills every existing song'
                      . ' via the shared <code>pdRecomputeForSong()</code> fold. NEVER auto-sets the'
                      . ' <code>LyricsPublicDomain</code> / <code>MusicPublicDomain</code> checkboxes — a'
                      . ' suggestion only, always adopted by an explicit curator click. Additive,'
                      . ' idempotent (the backfill is write-if-changed) — safe to re-run.',
            'button' => 'Run PD-From-Year Migration',
        ],
        /* Schema-completion probe (rule #19) — never `=> true`. The backfill itself
           is idempotent-by-recompute (the 'publication-metadata' idiom) and has no
           schema signal of its own, so this measures column presence only. */
        'probe' => static fn(\mysqli $db) =>
               !_migProbe_columnExists($db, 'tblSongs', 'LyricsPdFromYear')
            || !_migProbe_columnExists($db, 'tblSongs', 'MusicPdFromYear'),
    ],

    /* ---- #1862 — the RECONCILE (data-only, manual + docroot-sensitive) --------
       The static-file half of the HasAudio/HasSheetMusic union (includes/
       song_media_flags.php) depends on the EXECUTING docroot's filesystem, and
       alpha/beta/production share ONE database — so this is a single in-place
       reconcile run ONCE BY HAND, from the production docroot (the only one with
       the full /data/audio + /data/music corpus), never per-env and never via
       "Apply all". Defaults to a dry-run report; ?confirm=1 applies. */
    'reconcile-media-flags' => [
        'script' => 'migrate-reconcile-media-flags.php',
        /* #1862 — DATA-ONLY reconcile, docroot-sensitive: EXCLUDED from "Apply
           all" (both the JS bulk runner and the no-JS apply-all loop) and the
           pending counter — the same posture as 'backfill-canonical-songids'.
           A web run WITHOUT &confirm=1 only REPORTS a dry-run diff. */
        'manual' => true,
        /* #1862 — real dry-run report mode (mirrors 'backfill-canonical-songids'):
           renders a distinct "Dry-run (report only)" link alongside the confirm
           button rather than the drop-only single button the JSON-column DROP
           card uses. */
        'dryRunnable' => true,
        'card' => [
            'title'  => 'Reconcile HasAudio/HasSheetMusic (#1862)',
            'body'   => 'DATA REWRITE — recomputes <code>tblSongs.HasAudio</code> /'
                      . ' <code>HasSheetMusic</code> as the UNION of a hosted'
                      . ' <code>tblSongMedia</code> row and the legacy static'
                      . ' <code>/data/audio/*.mid|.mp3</code> / <code>/data/music/*.pdf</code> files —'
                      . ' run ONLY from the production docroot (the only one with the full media'
                      . ' corpus on disk); alpha/beta share the same database, so running this from'
                      . ' a docroot missing the static files would wrongly clear flags for songs whose'
                      . ' audio/sheet-music is genuinely only a static file elsewhere. Do NOT run via'
                      . ' &ldquo;Apply all&rdquo;. Defaults to <strong>dry-run</strong> (reports counts'
                      . ' + a sample of songs whose flags would flip, each direction); pass'
                      . ' <code>&amp;confirm=1</code> to apply. Data-only — no schema change. Writes a'
                      . ' <code>media_flags_reconciled_at</code> sentinel in <code>tblAppSettings</code>'
                      . ' on apply. Idempotent — safe to re-run.',
            'button' => 'Reconcile Media Flags (dry-run unless confirmed)',
        ],
        /* Sentinel-row probe (rule #19) — a data-only pass has no schema signal of
           its own (the 'publishers-entity' backfill idiom), so completion is a
           tblAppSettings row the migration writes only on a confirmed apply. */
        'probe' => static function (\mysqli $db): bool {
            try {
                $r = $db->query(
                    "SELECT 1 FROM tblAppSettings WHERE SettingKey = 'media_flags_reconciled_at' LIMIT 1"
                );
                $applied = $r && $r->fetch_row() !== null;
                if ($r) { $r->close(); }
                return !$applied;
            } catch (\Throwable $_e) {
                return false;   /* tblAppSettings absent on a fresh pre-install DB → not pending. */
            }
        },
    ],

    'component-label' => [
        'script' => 'migrate-add-component-label.php',
        'card' => [
            'title'  => 'Custom component labels (#1860 Phase 5)',
            'body'   => 'Adds <code>tblSongComponents.Label</code> — an optional custom DISPLAY'
                      . ' name for one section ("Kyrie", "isiZulu"), overriding the derived'
                      . ' "Verse 1" heading. Display-only: <code>Type</code> stays authoritative'
                      . ' for styling, arrangement and machine exports. Additive, idempotent,'
                      . ' dormant until a curator sets a label. Safe to re-run.',
            'button' => 'Run Component Label Migration',
        ],
        /* Single-object probe (rule #19) — never `=> true`. */
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblSongComponents', 'Label'),
    ],

    'bulk-import-dryrun' => [
        'script' => 'migrate-bulk-import-dryrun.php',
        'card' => [
            'title'  => 'ZIP bulk-import dry-run (#1911)',
            'body'   => 'Adds <code>tblBulkImportJobs.DryRun</code> — lets the async ZIP import'
                      . ' worker (and its status-poll endpoint) know a job was started as a'
                      . ' preview, since the static per-request flag single-file import uses'
                      . ' cannot survive past <code>fastcgi_finish_request()</code>. Additive,'
                      . ' idempotent, dormant until a curator ticks "Dry run" on a ZIP import.'
                      . ' Safe to re-run.',
            'button' => 'Run ZIP Dry-Run Migration',
        ],
        /* Single-object probe (rule #19) — never `=> true`. */
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblBulkImportJobs', 'DryRun'),
    ],

    'song-copyright-holders' => [
        'script' => 'migrate-song-copyright-holders.php',
        'card' => [
            'title'  => 'Multi-holder song copyright (#1900)',
            'body'   => 'Adds <code>tblSongCopyrightHolders</code> — a song&lt;-&gt;publisher'
                      . ' many-to-many (mirrors <code>tblSongbookPublishers</code>, #93) so a song'
                      . ' can carry an ORDERED LIST of copyright holders instead of just one.'
                      . ' Requires the Publishers registry migration to have run first (its'
                      . ' <code>PublisherId</code> foreign key references <code>tblPublishers</code>).'
                      . ' Additive, idempotent, dormant until Wave 4 Commit C8 wires the picker'
                      . ' + API. Safe to re-run.',
            'button' => 'Run Multi-Holder Copyright Migration',
        ],
        /* Single-object probe (rule #19) — never `=> true`. Placed at the END of
           the registry (array-key order IS apply order) because this table's
           PublisherId FK depends on 'publishers-entity' having already run. */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblSongCopyrightHolders'),
    ],

    'qr-cache' => [
        'script' => 'migrate-add-qr-cache.php',
        'card' => [
            'title'  => 'QR image cache (#1920)',
            'body'   => 'Creates <code>tblQrCache</code> — a server-side cache of CueRCode-generated'
                      . ' QR images keyed by a payload+options hash, so <code>/qr</code> and the'
                      . ' server PDF renderer stop round-tripping the CueRCode service for a picture'
                      . ' that never changes. Fail-open: absent table = today\'s behaviour.'
                      . ' Additive, idempotent, dormant. Safe to re-run.',
            'button' => 'Run QR Cache Migration',
        ],
        /* Single-object probe (rule #19) — never `=> true`. */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblQrCache'),
    ],

    'org-brand-colour' => [
        'script' => 'migrate-org-brand-colour.php',
        'card' => [
            'title'  => 'Organisation brand colour (#1840)',
            'body'   => 'Adds <code>tblOrganisations.BrandColor</code> (+ a dormant'
                      . ' <code>BrandJson</code> token bag) so a church can set its brand'
                      . ' colour for branded share-preview cards. Additive, idempotent,'
                      . ' dormant until an org sets a colour. Safe to re-run.',
            'button' => 'Run Brand Colour Migration',
        ],
        /* Multi-object OR-probe (rule #19) — a partial apply never shows the
           card green. */
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblOrganisations', 'BrandColor')
                                           || !_migProbe_columnExists($db, 'tblOrganisations', 'BrandJson'),
    ],

    'webhooks' => [
        'script' => 'migrate-add-webhooks.php',
        'card' => [
            'title'  => 'Partner webhooks platform (#1909)',
            'body'   => 'Creates the three dormant tables that back outbound partner'
                      . ' webhooks: <code>tblWebhookSubscriptions</code> (partner endpoints +'
                      . ' signing secret + event selectors), <code>tblWebhookEvents</code> (the'
                      . ' durable event ledger / outbox — ONE frozen payload per event) and'
                      . ' <code>tblWebhookDeliveries</code> (per-subscription delivery queue,'
                      . ' retry state and dead-letter surface). External systems subscribe to'
                      . ' events (song/songbook changed, set-list shared, service live) and'
                      . ' receive signed HTTP POST callbacks with retry + dead-lettering.'
                      . ' <strong>Entirely dormant</strong> until'
                      . ' <code>webhooks_enabled_channels</code> names a channel — until then a'
                      . ' clean no-op. Additive, idempotent — safe to re-run.',
            'button' => 'Run Partner Webhooks Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until ALL THREE tables exist,
           so a partial apply never shows the card green. Detects real completion. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblWebhookSubscriptions')
            || !_migProbe_tableExists($db, 'tblWebhookEvents')
            || !_migProbe_tableExists($db, 'tblWebhookDeliveries'),
    ],

    'scribd-link' => [
        'script' => 'migrate-scribd-link.php',
        'card' => [
            'title'  => 'Scribd external-link provider',
            'body'   => 'Adds Scribd (scribd.com — a document/sheet-music hosting service)'
                      . ' to <code>tblExternalLinkTypes</code> (#833), filed under the'
                      . ' <code>sheet-music</code> category alongside IMSLP, with a host'
                      . ' pattern in <code>tblExternalLinkPatterns</code> (#845) so pasting'
                      . ' a <code>scribd.com/document/…</code>, <code>/doc/…</code> or'
                      . ' <code>/presentation/…</code> URL auto-detects to Scribd in the'
                      . ' songs / songbooks external-links editors. Idempotent — the link'
                      . ' type upserts by Slug, the pattern guards on'
                      . ' (LinkTypeId, Host, PathPrefix) before inserting.',
            'button' => 'Run Scribd Link Migration',
        ],
        /* Single-sentinel probe (rule #19), same shape as
           'musicbrainz-style-links' / 'media-database-providers' /
           'extra-streaming-platforms' above: pending until the prerequisite
           registry tables exist AND the 'scribd' slug has been seeded. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblExternalLinkTypes')
                || !_migProbe_tableExists($db, 'tblExternalLinkPatterns')) {
                return false;
            }
            $stmt = $db->prepare(
                'SELECT 1 FROM tblExternalLinkTypes WHERE Slug = ? LIMIT 1'
            );
            $sentinel = 'scribd';
            $stmt->bind_param('s', $sentinel);
            $stmt->execute();
            $present = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return !$present;
        },
    ],

    /* #1968 P4 — the per-row media publish-state column. Additive + dormant:
       DEFAULT 'public' stamps every existing row, so the serving gate the P4
       read-path adds (commit 3) is a verified no-op for all current content
       until ingest lands AND the owner flips pp7_media_ingest_enabled. Safe to
       run early on any env — the column alone changes nothing. */
    'song-media-visibility' => [
        'script' => 'migrate-song-media-visibility.php',
        'card' => [
            'title'  => 'Song media visibility (#1968 P4)',
            'body'   => 'Adds <code>tblSongMedia.Visibility</code>'
                      . ' (<code>VARCHAR(20) NOT NULL DEFAULT &lsquo;public&rsquo;</code>)'
                      . ' — the per-row publish state ProPresenter media ingest'
                      . ' needs so imported bundle media can land curator-only'
                      . ' (<code>admin</code>) and be served publicly only when a'
                      . ' curator publishes it (owner decision D1). Growable,'
                      . ' app-validated vocabulary (VARCHAR not ENUM, rule #20 —'
                      . ' <code>org</code>/<code>pending</code> are reserved).'
                      . ' Additive, idempotent, a verified no-op for all existing'
                      . ' rows (every one is stamped <code>public</code>).',
            'button' => 'Run Song Media Visibility Migration',
        ],
        /* Single-column probe (rule #19): pending until the column exists. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_columnExists($db, 'tblSongMedia', 'Visibility'),
    ],

    /* #1968 — ProPresenter auto-advance timeline capture: DORMANT groundwork.
       Owner steer: build the schema now, keep usage OFF by default with a
       toggle, flesh out playback later. Additive-only: a new table nothing
       yet writes to, plus a settings row defaulting '0' that nothing yet
       reads a non-default value from — a verified no-op for every existing
       install until BOTH the capture code and the toggle are flipped. */
    'pp7-timeline-groundwork' => [
        'script' => 'migrate-pp7-timeline-groundwork.php',
        'card' => [
            'title'  => 'ProPresenter timeline groundwork (#1968)',
            'body'   => 'Creates <code>tblSongPresentationCues</code> — one row per'
                      . ' captured (song, arrangement, position) auto-advance cue'
                      . ' decoded from an imported ProPresenter'
                      . ' <code>Presentation.timeline</code> — and seeds the dormant'
                      . ' <code>tblAppSettings.pp7_timeline_import_enabled</code>'
                      . ' toggle at <code>&lsquo;0&rsquo;</code> (off). No playback'
                      . ' or auto-advance UI exists yet — this migration only adds'
                      . ' the storage + toggle for that later work. Additive,'
                      . ' idempotent, a verified no-op until the toggle is flipped'
                      . ' AND the capture code path is wired in (both land in this'
                      . ' same PR, but stay inert without the toggle).',
            'button' => 'Run ProPresenter Timeline Groundwork Migration',
        ],
        /* Single-table probe (rule #19): pending until the table exists. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblSongPresentationCues'),
    ],

    /* API-coverage plan 2026-08-28, C1/X2 — Android/FireOS push registration.
       Owner-approved Q2 default: a provider-column design (fcm | adm) so ONE
       table serves both Google FCM and Amazon ADM (Fire OS has no Google Play
       Services). Additive, idempotent, a verified no-op until includes/fcm.php
       is keyed AND a live trigger calls fcmSend() — neither is true yet. */
    'push-tokens' => [
        'script' => 'migrate-add-push-tokens.php',
        'card' => [
            'title'  => 'Android/FireOS push token registry (API-coverage C1)',
            'body'   => 'Creates <code>tblPushTokens</code> — the registration'
                      . ' store for Android/FireOS push notifications, keyed'
                      . ' by a <code>Provider</code> discriminator'
                      . ' (<code>fcm</code> = Google Firebase Cloud Messaging,'
                      . ' <code>adm</code> = Amazon Device Messaging for Fire'
                      . ' OS tablets) so one table serves both rather than'
                      . ' forking a near-identical second one. Distinct from'
                      . ' <code>tblApnsTokens</code> (Apple) and'
                      . ' <code>tblPushSubscriptions</code> (Web Push).'
                      . ' <strong>Entirely dormant</strong> — the'
                      . ' <code>fcm_register</code>/<code>fcm_unregister</code>'
                      . ' API actions only store/remove tokens; nothing sends a'
                      . ' push yet, and <code>includes/fcm.php</code>\'s sender'
                      . ' is an inert skeleton until an owner provisions real'
                      . ' FCM/ADM credentials. Additive, idempotent — safe to'
                      . ' re-run.',
            'button' => 'Run Push Token Registry Migration',
        ],
        /* Single-object probe (rule #19) — never `=> true`. */
        'probe' => static fn(\mysqli $db) => !_migProbe_tableExists($db, 'tblPushTokens'),
    ],

    /* #1266 Phase 1 — per-user song markup / notes: DORMANT backend groundwork.
       One new table (tblUserSongMarkup), a validators module
       (includes/user_markup.php) and three api.php actions
       (user_markup_list/_upsert/_delete) that nothing calls yet — Phase 2 (a
       SEPARATE later commit) wires the client. Additive, idempotent, a
       verified no-op until that client exists. */
    'user-song-markup' => [
        'script' => 'migrate-user-song-markup.php',
        'card' => [
            'title'  => 'Per-user song markup / notes (#1266 Phase 1)',
            'body'   => 'Creates <code>tblUserSongMarkup</code> — a signed-in'
                      . ' user&rsquo;s PRIVATE per-song markup: a note anchored'
                      . ' to a lyric line (or the whole song) and/or a'
                      . ' highlight span. Sibling in shape to'
                      . ' <code>tblLyricLineTranslations</code>/'
                      . ' <code>tblLyricLineAnnotations</code> (#1088) but'
                      . ' scoped to ONE user, never published. Both line'
                      . ' anchors are <code>SET NULL</code> on line death'
                      . ' (never CASCADE) so a note degrades to song-level'
                      . ' rather than being silently deleted.'
                      . ' <strong>Entirely dormant</strong> — the three new'
                      . ' <code>api.php</code> actions this ships alongside'
                      . ' have no client caller until Phase 2 lands. Additive,'
                      . ' idempotent — safe to re-run.',
            'button' => 'Run Per-User Song Markup Migration',
        ],
        /* Single-table probe (rule #19): pending until the table exists. */
        'probe' => static fn(\mysqli $db) =>
            !_migProbe_tableExists($db, 'tblUserSongMarkup'),
    ],

    /* #1929 — action-scope the shared login-attempts counter so an unrelated
       action (registration, email-verify, Apple sign-in, account deletion,
       the Service Mode congregant join code, …) can no longer inflate the
       LOGIN brute-force lockout. Additive, idempotent, never-weaker: every
       pre-existing row DEFAULTs to Action='login' (the conservative choice —
       it stays counted by the login lockout, never silently drops out of
       it), and the new column is dormant read-side until the paired code
       change (includes/rate_limit.php's loginAttemptsInsert()/
       authLoginIpFailureCount()) ships alongside it. */
    'login-attempts-action' => [
        'script' => 'migrate-add-login-attempts-action.php',
        'card' => [
            'title'  => 'Login-attempts action namespace (#1929)',
            'body'   => 'Adds <code>tblLoginAttempts.Action</code> — a real'
                      . ' action name (<code>login</code>,'
                      . ' <code>auth_register</code>, <code>email_verify</code>,'
                      . ' <code>auth_apple</code>, <code>account_delete</code>,'
                      . ' <code>service_join</code>, …) stamped on every row of'
                      . ' the app&rsquo;s shared per-IP attempts counter, so the'
                      . ' LOGIN brute-force lockout can finally count'
                      . ' <code>Action = &#39;login&#39;</code> rows only instead'
                      . ' of every failed attempt from an IP regardless of what'
                      . ' caused it. Pre-existing rows default to'
                      . ' <code>&#39;login&#39;</code> (never-weaker — they stay'
                      . ' counted, never silently drop out of the lockout).'
                      . ' Additive, idempotent. Safe to re-run.',
            'button' => 'Run Login Attempts Action Migration',
        ],
        /* Single-object probe (rule #19) — never `=> true`. */
        'probe' => static fn(\mysqli $db) => !_migProbe_columnExists($db, 'tblLoginAttempts', 'Action'),
    ],

    /* #2073 commit 2 — voice parts: echo spans, rounds/canon, review queue.
       Four dormant, additive tables extending the #1137 vocal-parts trio
       (ZERO ALTERs to that trio — it is sufficient as-is). Appended at the
       END of $MIGRATIONS (per the plan of record's "Design pass 7" §2,
       which is authoritative over an earlier draft's "insert directly
       after 'vocal-parts'" placement) — array order IS execution order,
       and every FK target these four tables need (tblVocalParts,
       tblLyricLines, tblLyrics, tblSongs, tblMusicians) already precedes
       this entry regardless of exactly where after them it sits, so the
       END is a safe, simple place for it.

       (Corrected 2026-09-08: this said "nothing in the app calls any of
       these tables yet". That was true when written and is not now —
       includes/lyric_rounds.php:997 inserts into tblLyricRounds and
       includes/vocal_parts.php:1154 selects from tblLyricLineVocalSpans;
       both are called from the editor and the public read path. Left as a
       correction rather than a silent reword, because these tables now
       hold real data, not an empty dormant shell.) */
    'vocal-parts-rounds' => [
        'script' => 'migrate-vocal-parts-rounds.php',
        'card' => [
            'title'  => 'Vocal parts: echo spans, rounds/canon, review queue (#2073)',
            'body'   => 'Creates <code>tblLyricLineVocalSpans</code> (sub-line echo /'
                      . ' mid-line voice-switch spans, code-point anchored),'
                      . ' <code>tblLyricRounds</code> + <code>tblLyricRoundVoices</code>'
                      . ' (round / canon / partner-song definitions with per-voice entry'
                      . ' offsets in lines, beats or ms — drives a future staggered'
                      . ' projection view) and <code>tblVocalPartSuggestions</code> (the'
                      . ' curator review queue a future voice-marker backfill batch will'
                      . ' write into). Requires the <code>Vocal / singing parts (#1137)</code>'
                      . ' card to have run first. Additive + idempotent. (Corrected'
                      . ' 2026-09-08: this used to say the tables &ldquo;ship empty &mdash;'
                      . ' nothing reads or writes them yet&rdquo;. That was true when'
                      . ' written and is not now &mdash; the editor writes rounds and the'
                      . ' song page reads voice spans from these tables. Left as a'
                      . ' correction rather than a silent reword, because these tables now'
                      . ' hold real data.)',
            'button' => 'Run Voice Parts (Rounds) Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending until ALL FOUR objects
           exist, so a partial apply (the migration dying between its four
           independently-guarded CREATE TABLEs) never shows this card
           green while one or more tables are still missing. */
        'probe' => static fn(\mysqli $db): bool =>
               !_migProbe_tableExists($db, 'tblLyricLineVocalSpans')
            || !_migProbe_tableExists($db, 'tblLyricRounds')
            || !_migProbe_tableExists($db, 'tblLyricRoundVoices')
            || !_migProbe_tableExists($db, 'tblVocalPartSuggestions'),
    ],

    /* #2073 commit 14 (D4) — the backfill BATCH that scans every song's
       lyrics for old-style plain-text voice markers ("WOMEN", "MEN: You
       are holy,", "(echo)") and writes each one into the
       tblVocalPartSuggestions review queue commit 2's migration created —
       NEVER applying anything to a song's real lyrics itself (that only
       happens once a curator clicks Accept on /manage/vocal-parts-review,
       #2073 commit 15). DATA WRITE across the WHOLE catalogue, so — unlike
       the schema-only 'vocal-parts-rounds' card right above — this one is
       'manual' + 'dryRunnable', mirroring 'cleanup-zero-line-components'
       (#2063) and 'reconcile-media-flags' (#1862): EXCLUDED from "Apply
       all" and the pending counter, defaults to a REPORT-ONLY dry run, and
       needs an explicit &confirm=1 to actually write a single row. */
    'vocal-parts-backfill' => [
        'script' => 'migrate-backfill-vocal-part-suggestions.php',
        'manual' => true,
        'dryRunnable' => true,
        'card' => [
            'title'  => 'Detect voice markers into a review queue (#2073)',
            'body'   => 'DATA WRITE — scans every song&rsquo;s lyrics for old-style'
                      . ' plain-text voice markers ("WOMEN", "MEN: You are holy,",'
                      . ' "(echo)") and queues each one as a suggestion in'
                      . ' <code>tblVocalPartSuggestions</code> for a curator to Accept,'
                      . ' Dismiss or Undo on <code>/manage/vocal-parts-review</code>.'
                      . ' NEVER changes a song&rsquo;s actual lyrics by itself — only a'
                      . ' curator&rsquo;s Accept does that. Requires the'
                      . ' <code>Vocal / singing parts (#1137)</code> and'
                      . ' <code>Vocal parts: echo spans, rounds/canon, review queue'
                      . ' (#2073)</code> cards to have run first. Do NOT run via'
                      . ' &ldquo;Apply all&rdquo;. Defaults to <strong>dry-run</strong>'
                      . ' (reports counts per form and per songbook); pass'
                      . ' <code>&amp;confirm=1</code> to write the suggestions.'
                      . ' Idempotent — a re-run refreshes still-open suggestions and'
                      . ' never touches one a curator already reviewed.',
            'button' => 'Detect Voice Markers (dry-run unless confirmed)',
        ],
        /* Sentinel-row probe (rule #19) — a data-only pass over pre-existing
           lyrics has no schema signal of its own (the 'reconcile-media-flags'
           / 'publishers-entity' idiom), so completion is a tblAppSettings row
           the migration writes only on a CONFIRMED apply. Deliberately NOT a
           "does >= 1 pending suggestion row exist" probe: a healthy, fully
           reviewed queue would then show this card as pending forever, which
           would invite someone to "fix" that by running it again — the
           sentinel instead answers "has this backfill ever been run", which
           only ever needs answering once. */
        'probe' => static function (\mysqli $db): bool {
            try {
                $r = $db->query(
                    "SELECT 1 FROM tblAppSettings WHERE SettingKey = 'vocal_parts_backfill_ran' LIMIT 1"
                );
                $applied = $r && $r->fetch_row() !== null;
                if ($r) {
                    $r->close();
                }
                return !$applied;
            } catch (\Throwable $_e) {
                return false;   /* tblAppSettings absent on a fresh pre-install DB → not pending. */
            }
        },
    ],
    /* #2132 (part of #2137, the shared language policy) — a song whose
       language nobody gave is "not known" (und), never English. Changes ONLY
       the column default; no existing song is rewritten (a stored 'en' cannot
       be told apart from a real English song — policy COMPAT-040). Schema-only,
       additive in effect, idempotent: safe in "Apply all". */
    'song-language-default-und' => [
        'script' => 'migrate-song-language-default-und.php',
        'card' => [
            'title'  => 'Song language: default to &ldquo;not known&rdquo; (und), not English (#2132)',
            'body'   => 'Changes the default of <code>tblSongs.Language</code> from'
                      . ' <code>en</code> to <code>und</code> (the standard code for'
                      . ' &ldquo;language not known&rdquo;), as the shared language policy'
                      . ' requires. A song saved without a language is no longer recorded'
                      . ' as English. <strong>No existing song is changed:</strong> a song'
                      . ' stored as <code>en</code> by the old default looks exactly like a'
                      . ' real English song, so rewriting them would be a guess. Only the'
                      . ' column&rsquo;s description changes, not its data. Idempotent &mdash;'
                      . ' safe to re-run.',
            'button' => 'Run Song Language Default Migration',
        ],
        /* Single-object probe (rule #19), read from the live schema — never
           `=> true`. Pending while the column exists and still defaults to
           anything other than 'und'. */
        'probe' => static function (\mysqli $db): bool {
            $default = _migProbe_columnDefaultValue($db, 'tblSongs', 'Language');
            return $default !== null && $default !== 'und';
        },
    ],
    /* #2131 (part of #2137, the shared language policy) — whole-song
       translations may use regional and script languages (pt-BR, zh-Hans).
       Drops the one hard link from tblSongTranslations.TargetLanguage to
       tblLanguages (bare codes only) plus the index MariaDB/MySQL created for
       it, so a migrated database matches a fresh schema.sql install. No data
       is changed; uq_Translation stays. Idempotent: safe in "Apply all". */
    'drop-song-translations-language-fk' => [
        'script' => 'migrate-drop-song-translations-language-fk.php',
        'card' => [
            'title'  => 'Translations: allow regional and script languages (#2131)',
            'body'   => 'Removes the <code>fk_Trans_Lang</code> link from'
                      . ' <code>tblSongTranslations.TargetLanguage</code> to'
                      . ' <code>tblLanguages</code>, which holds bare language codes only.'
                      . ' Until this runs, a whole-song translation in a regional or script'
                      . ' form (<code>pt-BR</code>, <code>zh-Hans</code>) cannot be linked; the'
                      . ' song editor skips it with a warning that points here. Also removes'
                      . ' the index the database created for that link, so this server matches'
                      . ' a fresh install. No data is changed, and the one-translation-per-language'
                      . ' rule stays. Idempotent &mdash; safe to re-run.',
            'button' => 'Run Translation Languages Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending while EITHER the link or
           its leftover index still exists, so a partial apply never shows the
           card as done. Read from the live schema — never `=> true`. */
        'probe' => static fn(\mysqli $db): bool =>
               _migProbe_constraintExists($db, 'tblSongTranslations', 'fk_Trans_Lang')
            || _migProbe_indexExists($db, 'tblSongTranslations', 'fk_Trans_Lang'),
    ],

    /* Account/profile rewrite, epic #2180, step B1 - ONE migration for the whole
       feature family (rule #20): three dormant tables plus a few additive
       columns, designed in one pass. Everything is empty and unused until later
       steps read or write it, so applying it is a verified no-op for every
       existing page. Normal (non-manual) card: purely additive, so safe in
       "Apply all". OWNER ACTION: check the MySQL version, take a backup, run it
       once from alpha (the database is shared). */
    'account-profile-foundation' => [
        'script' => 'migrate-account-profile-foundation.php',
        'card' => [
            'title'  => 'Account and profile foundation (#2180)',
            'body'   => 'Creates three empty tables &mdash; <code>tblUserProfileItems</code>'
                      . ' (small per-person settings with a change counter and delete markers),'
                      . ' <code>tblUserSyncTombstones</code> (delete markers for favourites and'
                      . ' custom tags) and <code>tblAccountEnrolKeys</code> (keys a phone app can'
                      . ' swap only for its own sign-in) &mdash; and adds a few optional columns:'
                      . ' <code>tblApiTokens.DeviceInstallId</code>/<code>IssuedVia</code>,'
                      . ' <code>tblApnsTokens.ApiTokenHash</code>,'
                      . ' <code>tblPushSubscriptions.Channel</code> and'
                      . ' <code>tblSongHistory.Source</code>/<code>Channel</code>/<code>Platform</code>.'
                      . ' <strong>Nothing uses them yet</strong>, so nothing changes for anyone.'
                      . ' <strong>Before running:</strong> check the MySQL version (8.0.12 or later adds'
                      . ' the columns almost instantly; an older server copies'
                      . ' <code>tblSongHistory</code>, which can be slow) and take a backup. The'
                      . ' history columns are added last. Idempotent &mdash; an interrupted run is'
                      . ' finished by running it again.',
            'button' => 'Run Account and Profile Foundation Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending while ANY table, column or
           index is missing, so a partial apply never shows the card as done.
           Read from the live schema - never `=> true`. */
        'probe' => static fn(\mysqli $db): bool =>
               !_migProbe_tableExists($db, 'tblUserProfileItems')
            || !_migProbe_tableExists($db, 'tblUserSyncTombstones')
            || !_migProbe_tableExists($db, 'tblAccountEnrolKeys')
            || !_migProbe_columnExists($db, 'tblApiTokens', 'DeviceInstallId')
            || !_migProbe_columnExists($db, 'tblApiTokens', 'IssuedVia')
            || !_migProbe_indexExists($db, 'tblApiTokens', 'idx_UserInstall')
            || !_migProbe_columnExists($db, 'tblApnsTokens', 'ApiTokenHash')
            || !_migProbe_indexExists($db, 'tblApnsTokens', 'idx_ApiToken')
            || !_migProbe_columnExists($db, 'tblPushSubscriptions', 'Channel')
            || !_migProbe_columnExists($db, 'tblSongHistory', 'Source')
            || !_migProbe_columnExists($db, 'tblSongHistory', 'Channel')
            || !_migProbe_columnExists($db, 'tblSongHistory', 'Platform'),
    ],

    /* Account/profile rewrite, epic #2180, step B2 - DESTRUCTIVE, run once.
       Blanks old personal links: it unlinks every old search row from the
       person who made it, and, for accounts already erased, blanks the address,
       browser, referrer, country and proxy details in the audit log and removes
       username/email from its details. 'manual' => true: EXCLUDED from "Apply
       all" and the pending counter; dry-run by default, ?confirm=1 to change a
       row. No schema change, so no schema.sql edit. OWNER ACTION: run only
       after step A4 is live on PRODUCTION (so no new links appear) and after a
       backup. UNDO: only from the backup. */
    'privacy-blank-legacy-links' => [
        'script' => 'migrate-privacy-blank-legacy-links.php',
        'manual' => true,
        'dryRunnable' => true,
        'card' => [
            'title'  => '&#9888; Blank old personal links in searches and the audit log (#2180)',
            'body'   => 'DATA CHANGE, run once &mdash; unlinks every old search in'
                      . ' <code>tblSearchQueries</code> from the person who made it (the search'
                      . ' text stays), and for accounts that are already erased blanks the internet'
                      . ' address, browser, referrer, country and proxy details in'
                      . ' <code>tblActivityLog</code> and removes <code>username</code>/'
                      . '<code>email</code> from its details (the rows stay, so what happened is'
                      . ' still recorded, just not who). Works in batches of 5,000.'
                      . ' <strong>Run it only after the &ldquo;stop recording who searched&rdquo;'
                      . ' change is live on production, and after a backup.</strong> It cannot be'
                      . ' undone except from the backup. Do NOT run via &ldquo;Apply all&rdquo;.'
                      . ' Defaults to <strong>dry-run</strong> (reports how many rows it would'
                      . ' change); pass <code>&amp;confirm=1</code> to apply. Idempotent &mdash; a'
                      . ' re-run finds nothing once done.',
            'button' => 'Blank Old Personal Links (dry-run unless confirmed)',
        ],
        /* Real data-derived probe (rule #19), never `=> true`: pending while any
           search row still names a person, or an erased account's audit row still
           holds personal details. Uses the SAME functions the run uses. */
        'probe' => static fn(\mysqli $db): bool => privacyLegacyPending($db),
    ],

    /* Accounts plan, #2300, phase W1 - ONE additive, dormant batch for the whole
       plan (rules #19, #20): four new empty tables and a few optional columns
       on existing ones. Nothing reads or writes any of it yet; every added
       column is optional or has a default, so older code on the shared database
       behaves as before. Normal (non-manual) card: purely additive, safe in
       "Apply all". Pure DDL, so no include (rule #41 does not apply). */
    'accounts-ux' => [
        'script' => 'migrate-accounts-ux.php',
        'card' => [
            'title'  => 'Accounts plan database additions (#2300)',
            'body'   => 'Creates four empty tables &mdash; <code>tblUserSetlistVersions</code>'
                      . ' (earlier copies of a set list), <code>tblAccountSecurityTokens</code>'
                      . ' (one-use links in security emails), <code>tblUserAvatars</code> (one'
                      . ' uploaded picture per person) and <code>tblUserPublicProfiles</code> (the'
                      . ' optional public page, off by default) &mdash; and adds optional columns to'
                      . ' <code>tblUsers</code> (the 30-day deletion wait), <code>tblSharedSetlists</code>,'
                      . ' <code>tblSongRequests</code> (messages and updates for the requester),'
                      . ' <code>tblPasswordResetTokens</code> (who issued a link) and'
                      . ' <code>tblOrganisationMembers</code> (a member&rsquo;s own yes to reset help).'
                      . ' Additive, idempotent and dormant: nothing uses any of it yet, and existing'
                      . ' rows change in no visible way. Safe to re-run.',
            'button' => 'Run Accounts Plan Database Additions Migration',
        ],
        /* Multi-object OR-probe (rule #19): pending while ANY table, column or
           index is missing, so a partial apply never shows the card as done.
           Read from the live schema - never `=> true`. */
        'probe' => static fn(\mysqli $db): bool =>
               !_migProbe_tableExists($db, 'tblUserSetlistVersions')
            || !_migProbe_tableExists($db, 'tblAccountSecurityTokens')
            || !_migProbe_tableExists($db, 'tblUserAvatars')
            || !_migProbe_tableExists($db, 'tblUserPublicProfiles')
            || !_migProbe_columnExists($db, 'tblUsers', 'DeletionRequestedAt')
            || !_migProbe_columnExists($db, 'tblUsers', 'DeletionDueAt')
            || !_migProbe_columnExists($db, 'tblUsers', 'DeletionReminderSentAt')
            || !_migProbe_indexExists($db, 'tblUsers', 'idx_DeletionDue')
            || !_migProbe_columnExists($db, 'tblSharedSetlists', 'ShowOnProfile')
            || !_migProbe_columnExists($db, 'tblSongRequests', 'MessageToRequester')
            || !_migProbe_columnExists($db, 'tblSongRequests', 'NotifyRequester')
            || !_migProbe_columnExists($db, 'tblSongRequests', 'StatusChangedAt')
            || !_migProbe_columnExists($db, 'tblSongRequests', 'RequesterSeenAt')
            || !_migProbe_columnExists($db, 'tblSongRequests', 'NotifiedAt')
            || !_migProbe_columnExists($db, 'tblPasswordResetTokens', 'IssuedByUserId')
            || !_migProbe_columnExists($db, 'tblPasswordResetTokens', 'Kind')
            || !_migProbe_indexExists($db, 'tblPasswordResetTokens', 'idx_IssuedBy')
            || !_migProbe_columnExists($db, 'tblOrganisationMembers', 'ResetHelpAllowedAt'),
    ],

    /* Public profile reports, #2300 W12 follow-up: ONE additive, dormant table (rules #19, #20) for the
       private "Report this page" form. Nothing reads or writes it until the report code runs. Normal
       (non-manual) card: purely additive, safe in "Apply all". Pure DDL, so no include (rule #41). */
    'public-profile-reports' => [
        'script' => 'migrate-public-profile-reports.php',
        'card' => [
            'title'  => 'Public profile reports (#2300)',
            'body'   => 'Creates one empty table, <code>tblPublicProfileReports</code>, that holds the private'
                      . ' reports visitors send about a public profile page. Only administrators who can edit'
                      . ' users can see them. Additive, idempotent and dormant: nothing uses it until the'
                      . ' report form is used, and existing rows change in no visible way. Safe to re-run.',
            'button' => 'Run Public Profile Reports Migration',
        ],
        /* Read from the live schema (rule #19), never `=> true`. */
        'probe' => static fn(\mysqli $db): bool => !_migProbe_tableExists($db, 'tblPublicProfileReports'),
    ],

    /* #2395 / D-105: when a sign-in last opened the admin area. ONE additive nullable column (rules #19, #20),
       so the admin "sign-in length" setting can really make people type their password again. Normal
       (non-manual) card: purely additive, safe in "Apply all". Pure DDL, no include (rule #41). Until it is
       applied the site behaves as before (the long sign-in cookie signs people back in). */
    'admin-token-last-used' => [
        'script' => 'migrate-admin-token-last-used.php',
        'card' => [
            'title'  => 'Admin sign-in last-used time (#2395)',
            'body'   => 'Adds one optional column, <code>tblApiTokens.AdminLastUsedAt</code>, that records when a'
                      . ' sign-in last opened an admin page. The &ldquo;Admin sign-in length&rdquo; setting needs it'
                      . ' to make people type their password again after the chosen time; until it is applied the'
                      . ' 30-day sign-in cookie signs people back in whatever the setting says. Additive and'
                      . ' idempotent. It also gives every sign-in that is live right now a starting value (the last'
                      . ' time it was seen), so people who use the admin area every day are not asked for the password'
                      . ' once. It only fills empty values, and it counts as applied only after that has worked; if it'
                      . ' fails the card stays pending and a re-run does it again. Safe to re-run.',
            'button' => 'Run Admin Sign-in Last-used Migration',
        ],
        /* Read from the live schema (rule #19), never `=> true`. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_columnExists($db, 'tblApiTokens', 'AdminLastUsedAt')) { return true; }
            /* The backfill counts as done only once its sentinel row exists (review round 3, item 12). */
            try {
                $r = $db->query("SELECT 1 FROM `tblAppSettings` WHERE `SettingKey` = 'admin_token_backfill_done' LIMIT 1");
                return $r === false || $r->fetch_row() === null;
            } catch (\Throwable $e) {
                return true;
            }
        },
    ],

    /* #2401 / D-116 / D-117: the record of why and when old activity-log rows were shortened or blanked.
       ONE additive, dormant table (rules #19, #20). Normal (non-manual) card: purely additive, safe in
       "Apply all". Pure DDL, no include (rule #41). The retention job refuses to change data without it. */
    'activity-log-retention-audit' => [
        'script' => 'migrate-activity-log-retention-audit.php',
        'card' => [
            'title'  => 'Activity-log clean-up record (#2401)',
            'body'   => 'Creates one empty table, <code>tblActivityLogRetentionRuns</code>, that records why and'
                      . ' when old activity-log rows were shortened or blanked. Nothing changes in the log by'
                      . ' applying this card: the clean-up itself is a separate job that needs a dry run, a'
                      . ' backup and your approval first. Additive, idempotent and dormant. Safe to re-run.',
            'button' => 'Run Activity-log Clean-up Record Migration',
        ],
        /* Read from the live schema (rule #19), never `=> true`. */
        'probe' => static fn(\mysqli $db): bool => !_migProbe_tableExists($db, 'tblActivityLogRetentionRuns'),
    ],
    /* #2410 S1: one-off repair of every songbook's saved song total. A book with songs but a saved total of 0
       answers "not found" on its page; before this fix, imports into an EXISTING book (and the Misc ingest) never
       refreshed the total on hosts without the database triggers. No schema change (schema.sql unaffected, rule #19).
       Normal (non-manual) card: it only rewrites a wrong cache from the real songs, so it is safe in "Apply all".
       The probe is LIVE: pending exactly while any saved total disagrees with the real number of visible songs.
       Loads its includes relative to this file, so the per-channel docroot rename cannot break it (rule #41). */
    'repair-songbook-songcount' => [
        'script' => 'migrate-repair-songbook-songcount.php',
        'card' => [
            'title'  => 'Songbook song totals repair (#2410)',
            'body'   => 'Rewrites each songbook\'s saved song total from the songs it really has. A songbook whose'
                      . ' saved total is wrongly 0 shows &ldquo;not found&rdquo; on its page even though it has'
                      . ' songs; on a host without the database triggers this could happen after an import into an'
                      . ' existing songbook. Changes no songs and no other data, only the saved totals that are'
                      . ' wrong. Idempotent. Safe to re-run.',
            'button' => 'Run Songbook Song Totals Repair',
        ],
        /* Read from the live data (rule #19), never `=> true`. */
        'probe' => static function (\mysqli $db): bool {
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook_count.php';
            try {
                return songbookCountsDrifted($db);
            } catch (\Throwable $e) {
                return false;
            }
        },
    ],
    /* #2423 / D-135: the planned end of a church service, so a service can run on while the leader is active but
       never past three hours after its plan. Additive column, normal (non-manual) card, safe in "Apply all".
       Pure DDL, no include (rule #41). Until applied the service ends at its first end time, as before. */
    'live-service-planned-end' => [
        'script' => 'migrate-live-service-planned-end.php',
        'card' => [
            'title'  => 'Church service planned end (#2423)',
            'body'   => 'Adds one optional column, <code>tblLiveFollowSessions.PlannedEndAt</code>, that remembers when'
                      . ' a church service was planned to end. A service can then keep running while its leader is'
                      . ' active, up to a fixed limit after that time. Additive and idempotent. Until it is applied a'
                      . ' service simply ends at its first end time, as before. Safe to re-run.',
            'button' => 'Run Church Service Planned End Migration',
        ],
        /* Read from the live schema (rule #19), never `=> true`. */
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_columnExists($db, 'tblLiveFollowSessions', 'PlannedEndAt');
        },
    ],
    /* #2419 phase 2a / D-131: several groups per person, group abilities, the three starting groups. Additive,
       idempotent, normal (non-manual) card. Pure SQL, no include (rule #41). The probe reads the live schema and
       data (rule #19): pending while any column or the table is missing, or the one-time seed marker is not set (the
       marker also covers the one-time copy of the old single groups). tblUsers.GroupId stays as a mirror, nothing is removed. */
    'user-groups-multi' => [
        'script' => 'migrate-user-groups-multi.php',
        'card' => [
            'title'  => 'Several groups per person (#2419)',
            'body'   => 'Lets a person be in more than one user group, with an optional end date for each. Adds'
                      . ' <code>GroupKey</code>, <code>Capabilities</code> and <code>CapSites</code> to'
                      . ' <code>tblUserGroups</code>, creates <code>tblUserGroupMemberships</code>, copies every'
                      . ' person\'s current group into it, and once creates the groups &ldquo;MWBM Team&rdquo;,'
                      . ' &ldquo;Developers&rdquo; and &ldquo;MWBM Insiders&rdquo; with <strong>nobody in them</strong>.'
                      . ' Nobody loses a group and nobody gains one. Additive and idempotent. Safe to re-run.',
            'button' => 'Run Several Groups Per Person Migration',
        ],
        /* Read from the live schema and data (rule #19), never `=> true`. */
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblUserGroupMemberships')) {
                return true;
            }
            foreach (['GroupKey', 'Capabilities', 'CapSites'] as $c) {
                if (!_migProbe_columnExists($db, 'tblUserGroups', $c)) {
                    return true;
                }
            }
            try {
                $r = $db->query("SELECT COUNT(*) FROM `tblAppSettings` WHERE `SettingKey` = 'user_groups_multi_seeded' AND `SettingValue` = '1'");
                /* The old single groups are copied ONCE, behind this same marker (review S1): a group choice made
                   later by a site that has not updated is never a reason to run again, so it is not probed. */
                return (int)$r->fetch_row()[0] === 0;
            } catch (\Throwable $e) {
                return true;
            }
        },
    ],
    /* #2418 / D-136: screenshot exceptions given straight to one person, with a required end date. Additive,
       idempotent, normal (non-manual) card, pure DDL (rule #41). The probe reads the live schema (rule #19): pending
       until the table exists. Nobody gets an exception from this card; an admin adds each one on the exceptions page. */
    'capture-exceptions' => [
        'script' => 'migrate-capture-exceptions.php',
        'card' => [
            'title'  => 'Screenshot exceptions for one person (#2418)',
            'body'   => 'Creates <code>tblCaptureExceptions</code>, the small list of people a global admin has allowed to take'
                      . ' screenshots of copyrighted songs directly (without a group), each with a required end date.'
                      . ' <strong>Nobody is added.</strong> Additive and idempotent. Safe to re-run.',
            'button' => 'Run Screenshot Exceptions Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_tableExists($db, 'tblCaptureExceptions');
        },
    ],
    /* #2419 (D-132): content locking one site at a time. Seeds the per-site row from the old single value
       ('1' -> all three sites, anything else -> none). INSERT IGNORE: idempotent, never overwrites an admin's
       choice. The probe reads the live data (rule #19): pending while the row does not exist. */
    'content-gating-channels' => [
        'script' => 'migrate-add-content-gating-channels.php',
        'card' => [
            'title'  => 'Content locking per site (#2419)',
            'body'   => 'Makes content locking a separate on/off for each site (alpha, beta, live) instead of one'
                      . ' switch for all three. Copies the old single value across: if locking is off everywhere now'
                      . ' it stays off everywhere, and if it was on it stays on for all three. Seeds one row in'
                      . ' <code>tblAppSettings</code>; the old row stays as a safe mirror. Nothing changes for'
                      . ' anyone. Idempotent and safe to re-run; it never overwrites a choice an admin has made.',
            'button' => 'Run Content Locking Per Site Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            try {
                $stmt = $db->prepare("SELECT 1 FROM `tblAppSettings` WHERE `SettingKey` = 'content_gating_channels' LIMIT 1");
                $stmt->execute();
                $row = $stmt->get_result()->fetch_row();
                $stmt->close();
                return $row === null;
            } catch (\Throwable $e) {
                return true;
            }
        },
    ],
    /* #2423: service times keep their own copy of the church number; a venue move used to leave them behind. The code now
       keeps them in step and judges by the venue; this repairs old rows. Idempotent, pure SQL (rule #41), schema unchanged
       (no schema.sql edit). The probe reads the live data (rule #19): pending while any service time disagrees with its venue. */
    'repair-schedule-org' => [
        'script' => 'migrate-repair-schedule-org.php',
        'card' => [
            'title'  => 'Repair service-time churches (#2423)',
            'body'   => 'Fixes any service time that still belongs to a different church from the venue it sits at (this could'
                      . ' happen after a venue was moved to another church). Changes nothing else. Idempotent and safe to re-run.',
            'button' => 'Run Service-Time Repair',
        ],
        'probe' => static function (\mysqli $db): bool {
            if (!_migProbe_tableExists($db, 'tblOrgServiceSchedules') || !_migProbe_tableExists($db, 'tblOrgVenues')) {
                return false;
            }
            try {
                $r = $db->query('SELECT 1 FROM `tblOrgServiceSchedules` s JOIN `tblOrgVenues` v ON v.`Id` = s.`VenueId` WHERE s.`OrgId` <> v.`OrgId` LIMIT 1');
                return $r->fetch_row() !== null;
            } catch (\Throwable $e) {
                return true;
            }
        },
    ],
    /* #2439 (D-148): an organisation's own choice of which songs count as public domain for exports. Additive,
       idempotent, pure DDL (rule #41). The probe reads the live schema (rule #19): pending until BOTH columns exist. */
    'export-pd-basis' => [
        'script' => 'migrate-export-pd-basis.php',
        'card' => [
            'title'  => 'Public-domain choice for organisations (#2439)',
            'body'   => 'Adds <code>tblOrganisations.ExportPdBasis</code> and <code>ExportPdBasisAllowed</code>, so a global admin'
                      . ' can let an organisation choose which songs count as public domain for its exports.'
                      . ' <strong>Nothing is chosen and nothing changes.</strong> Additive and idempotent. Safe to re-run.',
            'button' => 'Run Public-Domain Choice Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_columnExists($db, 'tblOrganisations', 'ExportPdBasis')
                || !_migProbe_columnExists($db, 'tblOrganisations', 'ExportPdBasisAllowed');
        },
    ],
    /* #2134: a request with no language was filed as English. Changes only the column's default (rule #19 probe reads
       the live schema); no stored request is touched. Pure SQL (rule #41). */
    'song-request-language-und' => [
        'script' => 'migrate-song-request-language-und.php',
        'card' => [
            'title'  => 'Song requests: default language to &ldquo;not known&rdquo; (und) (#2134)',
            'body'   => 'Changes the default of <code>tblSongRequests.Language</code> from <code>en</code> to'
                      . ' <code>und</code> (&ldquo;language not known&rdquo;). <strong>No stored request is changed.</strong>'
                      . ' Only the column&rsquo;s description changes. Idempotent and safe to re-run.',
            'button' => 'Run Request Language Default Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            $default = _migProbe_columnDefaultValue($db, 'tblSongRequests', 'Language');
            return $default !== null && $default !== 'und';
        },
    ],
    /* #2441: tables and columns for applying a song's details to its other copies. Additive, idempotent, pure DDL
       (rule #41). Multi-object probe (rule #19): pending until every table and column exists. */
    'linked-song-details' => [
        'script' => 'migrate-linked-song-details.php',
        'card' => [
            'title'  => 'Linked song details (#2441)',
            'body'   => 'Adds six tables and four columns used to find copies of a hymn in other songbooks, apply details'
                      . ' from one copy to the others with Undo, and remember accepted differences and a person\'s answers.'
                      . ' <strong>Nothing already stored is changed.</strong> Additive and idempotent. Safe to re-run.',
            'button' => 'Run Linked Song Details Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_tableExists($db, 'tblSongMatchKeys')
                || !_migProbe_tableExists($db, 'tblSongMatchState')
                || !_migProbe_tableExists($db, 'tblSongDetailBatches')
                || !_migProbe_tableExists($db, 'tblSongDetailBatchItems')
                || !_migProbe_tableExists($db, 'tblSongDetailDifferences')
                || !_migProbe_indexExists($db, 'tblSongDetailDifferences', 'uq_song_field_value')
                /* The old one-row-per-detail key must be gone too, as linkedDetailsDifferencesReady() requires (#2488). */
                || _migProbe_indexExists($db, 'tblSongDetailDifferences', 'uq_song_field')
                || !_migProbe_tableExists($db, 'tblSongLinkAnswers')
                || !_migProbe_columnExists($db, 'tblSongLinkSuggestions', 'ReasonsJson')
                || !_migProbe_columnExists($db, 'tblSongLinkSuggestions', 'WordsMatch')
                || !_migProbe_columnExists($db, 'tblSongLinkSuggestions', 'MusicMatch')
                || !_migProbe_columnExists($db, 'tblSongLinkSuggestions', 'RunId');
        },
    ],
    /* #1766 step 3a: the book import inbox. Additive, idempotent, pure DDL (rule #41). Multi-object probe
       (rule #19): pending until all eight tables exist, so a half-finished run stays pending. */
    'import-inbox' => [
        'script' => 'migrate-import-inbox.php',
        'card' => [
            'title'  => 'Book import inbox (#1766)',
            'body'   => 'Adds eight tables that hold scanned books while a person checks their songs,'
                      . ' and one songbook column that remembers a hidden book partners have not been told of.'
                      . ' <strong>Nothing already stored is changed.</strong> Additive and idempotent. Safe to re-run.',
            'button' => 'Run Book Import Inbox Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_tableExists($db, 'tblImportSources')
                || !_migProbe_tableExists($db, 'tblImportChecks')
                || !_migProbe_tableExists($db, 'tblImportRuns')
                || !_migProbe_tableExists($db, 'tblImportFiles')
                || !_migProbe_tableExists($db, 'tblImportPages')
                || !_migProbe_tableExists($db, 'tblImportPageTexts')
                || !_migProbe_tableExists($db, 'tblImportItems')
                || !_migProbe_tableExists($db, 'tblImportItemEvents')
                || !_migProbe_columnExists($db, 'tblSongbooks', 'AnnouncementOwed');
        },
    ],
    /* #2486, D-197: a church's export defaults. Additive, idempotent, pure DDL (rule #41). */
    'org-export-defaults' => [
        'script' => 'migrate-org-export-defaults.php',
        'card' => [
            'title'  => 'Church export defaults (#2486)',
            'body'   => 'Adds one empty column so a church can set what goes in ProPresenter\'s Album box'
                      . ' for its members. <strong>Nothing already stored is changed.</strong> Safe to re-run.',
            'button' => 'Run Church Export Defaults Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_columnExists($db, 'tblOrganisations', 'ExportDefaultsJson');
        },
    ],
    'activity-log-counted-lines' => [
        'script' => 'migrate-activity-log-counted-lines.php',
        'card' => [
            'title'  => 'Counted activity-log lines (#2497)',
            'body'   => 'Adds three columns so that the checks a phone makes every few seconds during a service are kept'
                      . ' as one line with a count. <strong>Nothing already stored is changed.</strong> It may take a'
                      . ' while on a large log. Safe to re-run.',
            'button' => 'Run Counted Log Lines Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_columnExists($db, 'tblActivityLog', 'HitCount')
                || !_migProbe_columnExists($db, 'tblActivityLog', 'LastAt')
                || !_migProbe_columnExists($db, 'tblActivityLog', 'RollupKey')
                || !_migProbe_indexExists($db, 'tblActivityLog', 'uq_RollupKey');
        },
    ],
    /* #2523, D-216: usage records outlive a deleted song. Pending until the shape is right AND the rows are filled. */
    'usage-events-keep' => [
        'script' => 'migrate-usage-events-keep.php',
        /* Held back from "Apply all pending": all three sites share one database, and an older
           site's reports leave out deleted songs. manualNote replaces the "destructive" wording. */
        'manual' => true,
        'manualNote' => 'run it by hand once all three sites have the new version',
        'card' => [
            'title'  => 'Usage records kept (#2523)',
            'body'   => 'Keeps a song\'s licence-usage records when the song is deleted for good, so CCLI reports still'
                      . ' count them. <strong>No record is removed.</strong> Run it once the new version is on all'
                      . ' three sites. Safe to re-run.',
            'button' => 'Run Usage Records Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'usage_records.php';
            return !usageRecordsShapeReady($db) || usageRecordsHasUnfilled($db);
        },
    ],
    /* #2544, D-226/D-227: song titles in Title Case. Additive; changes no stored title (rule #41). */
    'title-case' => [
        'script' => 'migrate-title-case.php',
        'card' => [
            'title'  => 'Title Case song titles (#2544)',
            'body'   => 'Adds the "keep my capitals exactly as typed" tick to song, other and work titles, keeps the'
                      . ' wording a title was typed as, and adds the list that lets a title clean-up be undone. <strong>No title is changed.</strong> Safe to re-run.',
            'button' => 'Run Title Case Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return !_migProbe_columnExists($db, 'tblSongs', 'TitleAsTyped')
                || !_migProbe_columnExists($db, 'tblSongAlternativeTitles', 'TitleAsTyped')
                || !_migProbe_columnExists($db, 'tblWorks', 'TitleAsTyped')
                || !_migProbe_columnExists($db, 'tblSongs', 'TitleTyped')
                || !_migProbe_columnExists($db, 'tblSongAlternativeTitles', 'TitleTyped')
                || !_migProbe_columnExists($db, 'tblWorks', 'TitleTyped')
                || !_migProbe_tableExists($db, 'tblTitleCaseChanges');
        },
    ],
    /* #2604, D-259: old addresses of Works joined by hand. Additive; changes no Work (rule #41). */
    'work-redirects' => [
        'script' => 'migrate-work-redirects.php',
        'card' => [
            'title'  => 'Work address redirects (#2604)',
            'body'   => 'Adds the list that keeps old work addresses working after two works are joined on'
                      . ' Manage works, and lets a join be undone. <strong>No work is changed.</strong> Safe to re-run.',
            'button' => 'Run Work Redirects Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return _migProbe_tableExists($db, 'tblWorks') && !_migProbe_tableExists($db, 'tblWorkRedirects');
        },
    ],
    /* #2604, D-263: which Work numbers came from a song. Two empty columns; changes no row (rule #41). */
    'work-song-number-source' => [
        'script' => 'migrate-work-song-number-source.php',
        'card' => [
            'title'  => 'Which work numbers came from a song (#2604)',
            'body'   => 'Lets a corrected ISWC or CCLI number follow onto a work only when the song itself put the'
                      . ' number there, so a number a person typed is never replaced. <strong>No work is changed.</strong>'
                      . ' Safe to re-run.',
            'button' => 'Run Work Number Source Migration',
        ],
        'probe' => static function (\mysqli $db): bool {
            return _migProbe_tableExists($db, 'tblWorkSongs')
                && (!_migProbe_columnExists($db, 'tblWorkSongs', 'IswcFromSong')
                    || !_migProbe_columnExists($db, 'tblWorkSongs', 'CcliFromSong'));
        },
    ],
    /* #2598, D-260: capitals of stored songbook codes. Data only; the owner runs it after a backup. */
    'songbook-code-capitals' => [
        'script' => 'migrate-songbook-code-capitals.php',
        'manual' => true,
        'manualNote' => 'back up the database, then run it by hand',
        'card' => [
            'title'  => 'Songbook code capitals (#2598)',
            'body'   => 'Some songs were saved with their songbook code in the wrong capitals (MISC where the book is'
                      . ' Misc). This gives those the songbook\'s own spelling. <strong>Only capitals change: every'
                      . ' song keeps its ID and number.</strong> Back up first. Safe to re-run.',
            'button' => 'Tidy Songbook Code Capitals',
        ],
        'probe' => static function (\mysqli $db): bool {
            require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'songbook_code_capitals.php';
            return songbookCodeCapitalsPending($db);
        },
    ],
];
