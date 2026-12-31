<?php

declare(strict_types=1);

/**
 * iHymns — "Check a person": what would this person see, and why? (#2419 phase 1)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: an admin picks a person (and, if they like, a song) and gets plain
 * sentences saying what that person can read, play or download, and which
 * setting is responsible. It only READS. It never changes anything and it
 * never shows a song's words.
 *
 * WHY THIS FILE HAS NO RULES OF ITS OWN (rule #34/#35, plan section 3.2):
 * every answer comes from the code that decides for real readers —
 *   - accessViewerContext() / accessViewerAssemble()  (includes/access_context.php)
 *   - checkTierAccess() through TIER_ACTION_CAP_MAP   (includes/ccli_validator.php)
 *   - licenceType() / licenceCovers()                 (includes/licence_registry.php)
 *   - pdScopeDecide() and its fact readers            (includes/pd_scope.php)
 *   - checkContentAccess()                            (includes/content_access.php, rule #8)
 * This file only asks them, then words the answers. A second copy of a rule here
 * would drift from the real one, and an admin would be told something untrue.
 *
 * It is the ONE report builder: the page /manage/access-check and the API action
 * admin_access_check both call accessCheckPersonReport() (rule #22).
 *
 * @see manage/access-check.php   the page
 * @see api.php                   action admin_access_check (same entitlement: view_users)
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_context.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'licence_registry.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_access.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'user_groups.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'capture_protection.php';

/**
 * Plain wording for each gateable action. Every key of TIER_ACTION_CAP_MAP must
 * appear here (the guard test-access-check-person.php derives that from the tree);
 * an unlisted action still prints, using its own key, so a new ability never vanishes.
 */
const ACCESS_CHECK_ACTION_LABELS = [
    'view_lyrics'      => 'read lyrics',
    'view_copyrighted' => 'read copyrighted lyrics',
    'play_audio'       => 'play audio',
    'play_video'       => 'play video',
    'download_midi'    => 'download MIDI files',
    'download_pdf'     => 'download sheet music (PDF)',
    'offline_save'     => 'save songs for offline use',
];

/** The three sites, in the order they are shown: the setting name is the site's own name. */
const ACCESS_CHECK_SITES = [
    'production' => 'the live site',
    'beta'       => 'the beta site',
    'alpha'      => 'the alpha site',
];

/** Platforms the song check accepts (the same free-text vocabulary checkContentAccess understands). */
const ACCESS_CHECK_PLATFORMS = ['PWA', 'Apple', 'Android'];

/** Plain wording for one action key. */
function accessCheckActionLabel(string $action): string
{
    return ACCESS_CHECK_ACTION_LABELS[$action] ?? str_replace('_', ' ', $action);
}

/**
 * Find people by name, username or email. Returns at most 20 rows, never a
 * password or other secret. The search text is bound, and its % and _ are
 * escaped so typing them finds only a literal match.
 *
 * @return list<array{id:int,username:string,displayName:string,role:string,isActive:bool}>
 */
function accessCheckPersonFind(\mysqli $db, string $query): array
{
    $query = trim($query);
    if ($query === '') {
        return [];
    }
    if (ctype_digit($query)) {
        $id = (int)$query;
        $st = $db->prepare('SELECT `Id`, `Username`, `DisplayName`, `Role`, `IsActive` FROM `tblUsers` WHERE `Id` = ? LIMIT 1');
        $st->bind_param('i', $id);
    } else {
        $like = '%' . addcslashes(mb_substr($query, 0, 100), '\\%_') . '%';
        $st = $db->prepare(
            'SELECT `Id`, `Username`, `DisplayName`, `Role`, `IsActive` FROM `tblUsers`
              WHERE `Username` LIKE ? OR `Email` LIKE ? OR `DisplayName` LIKE ?
              ORDER BY `Username` ASC LIMIT 20'
        );
        $st->bind_param('sss', $like, $like, $like);
    }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'          => (int)$r['Id'],
            'username'    => (string)$r['Username'],
            'displayName' => (string)$r['DisplayName'],
            'role'        => (string)$r['Role'],
            'isActive'    => (int)$r['IsActive'] === 1,
        ];
    }
    return $out;
}

/**
 * The full report for one person. Returns null when there is no such person.
 *
 * @param string $songId   Optional SongId: adds a "this song" section (title and verdicts only, never the words).
 * @param string $platform One of ACCESS_CHECK_PLATFORMS (anything else becomes 'PWA').
 * @return array<string,mixed>|null
 */
function accessCheckPersonReport(\mysqli $db, int $userId, string $songId = '', string $platform = 'PWA'): ?array
{
    if (!in_array($platform, ACCESS_CHECK_PLATFORMS, true)) {
        $platform = 'PWA';
    }

    $st = $db->prepare(
        'SELECT u.`Id`, u.`Username`, u.`DisplayName`, u.`Role`, u.`IsActive`, u.`AccessTier`
           FROM `tblUsers` u
          WHERE u.`Id` = ? LIMIT 1'
    );
    $st->bind_param('i', $userId);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$u) {
        return null;
    }

    $who = trim((string)$u['DisplayName']) !== '' ? (string)$u['DisplayName'] : (string)$u['Username'];

    /* The real "who is asking" struct. [] = no API-key bypass and no header reads. */
    $viewer = accessViewerContext($userId, $platform, null, []);
    $tier   = (string)$viewer['tier'];
    $own    = trim((string)$u['AccessTier']) !== '' ? (string)$u['AccessTier'] : 'public';

    /* ---- membership level ---- */
    $tierNames = [];
    try {
        $r = $db->query('SELECT `Name`, `DisplayName` FROM `tblAccessTiers`');
        foreach ($r->fetch_all(MYSQLI_ASSOC) as $t) {
            $tierNames[(string)$t['Name']] = (string)$t['DisplayName'];
        }
    } catch (\Throwable $e) {
        $tierNames = [];
    }
    $tierLabel = static fn(string $n): string => $tierNames[$n] ?? $n;
    $level = [
        'own'            => $own,
        'ownLabel'       => $tierLabel($own),
        'effective'      => $tier,
        'effectiveLabel' => $tierLabel($tier),
        'raisedByChurch' => $tier !== $own,
    ];
    $levelSentence = $level['raisedByChurch']
        ? sprintf('%s holds the membership level "%s", and a church or licence they belong to brings the higher level "%s", which applies.', $who, $level['ownLabel'], $level['effectiveLabel'])
        : sprintf('%s holds the membership level "%s".', $who, $level['effectiveLabel']);

    /* ---- groups (several per person since #2419; ONE reader: includes/user_groups.php) ---- */
    $groups = [];
    foreach (userGroupsOf($db, $userId) as $g) {
        $groups[] = ['id' => $g['id'], 'name' => $g['name']];
    }
    $groupNames = array_map(static fn(array $g): string => '"' . $g['name'] . '"', $groups);
    $groupSentence = $groups
        ? sprintf('%s is in the user %s %s. Groups do not change what songs they can see.', $who, count($groups) === 1 ? 'group' : 'groups', implode(', ', $groupNames))
        : sprintf('%s is not in any user group.', $who);

    /* ---- churches and licences ---- */
    $orgs = [];
    try {
        $st = $db->prepare('SELECT o.`Name` FROM `tblOrganisationMembers` m JOIN `tblOrganisations` o ON o.`Id` = m.`OrgId` WHERE m.`UserId` = ? ORDER BY o.`Name`');
        $st->bind_param('i', $userId);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $o) {
            $orgs[] = (string)$o['Name'];
        }
        $st->close();
    } catch (\Throwable $e) {
        $orgs = [];
    }
    $licences = [];
    foreach (array_values(array_unique(array_map('strval', $viewer['licences']))) as $key) {
        $lt = licenceType($db, $key);
        $licences[] = [
            'key'           => $key,
            'label'         => $lt['label'] ?? $key,
            'coversLyrics'  => licenceCovers($db, $key, 'lyrics_display'),
            'confersLevel'  => $lt['confersTier'] ?? null,
        ];
    }
    $licenceSentence = $licences
        ? sprintf('Licences that apply: %s.', implode(', ', array_map(static fn($l) => $l['label'] . ($l['coversLyrics'] ? ' (covers showing lyrics)' : ''), $licences)))
        : sprintf('%s has no licence, personal or through a church.', $who);

    /* ---- what they may do: the level, plus words opened by their own licence (D-164) ---- */
    $lockingOn = (bool)$viewer['gatingEnabled'];
    $abilities = [];
    foreach (array_keys(TIER_ACTION_CAP_MAP) as $action) {
        $abilities[] = [
            'action'  => $action,
            'label'   => accessCheckActionLabel($action),
            'allowed' => !empty($viewer['caps'][$action]),
        ];
    }
    $lockingSentence = $lockingOn
        ? 'Content locking is ON here, so these abilities are enforced. They come from the membership level; a licence of their own that covers showing lyrics also opens the words.'
        : 'Content locking is OFF here, so these abilities are not enforced at the moment: the list shows what would apply once locking is switched on.';

    /* ---- public-domain rule, per site (same facts and same decision function as real readers) ---- */
    $csv = (string)(getAppSetting(PD_SCOPE_SETTING_KEY, PD_SCOPE_DEFAULT_CSV) ?? PD_SCOPE_DEFAULT_CSV);
    $tierAllows    = pdScopeTierAllowsCopyrighted($tier);
    $licenceCovers = pdScopeUserLicenceCoversLyrics($userId);
    $publicDomain  = [];
    foreach (ACCESS_CHECK_SITES as $site => $siteLabel) {
        $ruleOn = pdScopeChannelListed($csv, $site);
        $state  = pdScopeDecide([
            'ruleOn' => $ruleOn, 'bypass' => false, 'tierAllows' => $tierAllows,
            'licenceCovers' => $licenceCovers, 'presenceLicensed' => false,
        ]);
        $why = match (true) {
            $state === 'off'        => 'the public-domain rule is not switched on for this site',
            $tierAllows             => 'their membership level allows copyrighted lyrics',
            $licenceCovers          => 'a licence they hold covers showing lyrics',
            default                 => 'the public-domain rule is on, their membership level does not allow copyrighted lyrics, and no licence they hold covers lyrics',
        };
        $says = match ($state) {
            'off'        => 'sees songs as everyone does',
            'licensed'   => 'sees every song their other settings allow',
            default      => 'sees only songs confirmed as public domain',
        };
        $publicDomain[] = [
            'site' => $site, 'siteLabel' => $siteLabel, 'ruleOn' => $ruleOn, 'state' => $state,
            'sentence' => sprintf('On %s %s %s, because %s.', $siteLabel, $who, $says, $why),
        ];
    }

    /* ---- screenshot permission (#2418): the SAME core the apps' app_status reads, one sentence per site ---- */
    $shotSites = [];
    $shotParts = [];
    foreach (ACCESS_CHECK_SITES as $site => $siteLabel) {
        $cx = captureExceptionFor($db, $userId, $site);
        if ($cx['allowed']) {
            $until = $cx['until'] === null ? 'with no end date' : 'until ' . gmdate('j F Y H:i', $cx['until']) . ' UTC';
            $line  = sprintf('On %s %s may take screenshots of copyrighted songs, %s. %s', $siteLabel, $who, $until, $cx['why']);
        } else {
            $line = sprintf('On %s %s may not take screenshots of copyrighted songs. %s', $siteLabel, $who, $cx['why']);
        }
        $shotSites[] = ['site' => $site, 'siteLabel' => $siteLabel, 'allowed' => $cx['allowed'], 'sentence' => $line];
        $shotParts[] = $line;
    }
    $screenshot = [
        'available' => true,
        'sites'     => $shotSites,
        'sentence'  => implode(' ', $shotParts),
    ];

    $report = [
        'person'        => ['id' => (int)$u['Id'], 'username' => (string)$u['Username'], 'displayName' => (string)$u['DisplayName'], 'role' => (string)$u['Role'], 'isActive' => (int)$u['IsActive'] === 1],
        'level'         => $level + ['sentence' => $levelSentence],
        'groups'        => ['items' => $groups, 'sentence' => $groupSentence],
        'churches'      => $orgs,
        'licences'      => ['items' => $licences, 'sentence' => $licenceSentence],
        'contentLocking' => ['on' => $lockingOn, 'sentence' => $lockingSentence],
        'abilities'     => $abilities,
        'publicDomain'  => $publicDomain,
        'screenshot'    => $screenshot,
        'song'          => null,
        'platform'      => $platform,
    ];

    /* ---- one song (optional): the real special-rule verdict plus the public-domain facts ---- */
    $songId = trim($songId);
    if ($songId !== '') {
        $report['song'] = accessCheckSongSection($db, $userId, $who, $songId, $platform, $publicDomain);
    }

    return $report;
}

/**
 * The "this song" section: title, the special-rule verdict, and how the public-domain
 * rule treats this song for this person. Never any lyric text.
 *
 * @param list<array<string,mixed>> $publicDomain per-site states already worked out above
 * @return array<string,mixed>
 */
function accessCheckSongSection(\mysqli $db, int $userId, string $who, string $songId, string $platform, array $publicDomain): array
{
    $st = $db->prepare('SELECT `Title` FROM `tblSongs` WHERE `SongId` = ? LIMIT 1');   /* @deleted-visible: @disabled-visible: an admin check names a song even if it is hidden from readers */
    $st->bind_param('s', $songId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return ['found' => false, 'songId' => $songId, 'sentence' => 'No song has that number. Song numbers look like CP-123.'];
    }

    try {
        $rule = checkContentAccess('song', $songId, $userId, $platform);
        $ruleAllowed = !empty($rule['allowed']);
        $ruleReason  = (string)($rule['reason'] ?? '');
    } catch (\Throwable $e) {
        $ruleAllowed = false;
        $ruleReason  = 'The special rules could not be read.';
    }

    $facts = pdScopeSongFacts($db, $songId);
    $perSite = [];
    foreach ($publicDomain as $site) {
        if ($site['state'] !== 'restricted') {
            $perSite[] = ['site' => $site['site'], 'siteLabel' => $site['siteLabel'], 'sentence' => sprintf('On %s the public-domain rule does not limit this person.', $site['siteLabel'])];
            continue;
        }
        $perSite[] = [
            'site' => $site['site'], 'siteLabel' => $site['siteLabel'],
            'sentence' => match (true) {
                $facts['lyrics'] && $facts['music'] => sprintf('On %s they see this song in full, because its words and music are both confirmed public domain.', $site['siteLabel']),
                $facts['lyrics']                    => sprintf('On %s they see the words but not the music, because only the words are confirmed public domain.', $site['siteLabel']),
                default                             => sprintf('On %s this song does not exist for them, because its words are not confirmed public domain.', $site['siteLabel']),
            },
        ];
    }

    return [
        'found'    => true,
        'songId'   => $songId,
        'title'    => (string)$row['Title'],
        'specialRules' => [
            'allowed'  => $ruleAllowed,
            'sentence' => $ruleAllowed
                ? sprintf('No special rule stops %s from opening this song.', $who)
                : sprintf('A special rule stops %s from opening this song%s.', $who, $ruleReason !== '' ? ': ' . $ruleReason : ''),
        ],
        'publicDomainFacts' => $facts,
        'publicDomain'      => $perSite,
    ];
}
