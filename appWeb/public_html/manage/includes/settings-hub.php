<?php

declare(strict_types=1);

/**
 * iHymns — the Settings hub: topic registry and helpers (#2419, D-133)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the Settings page used to be one very long page with 22 blocks. It is
 * now a front page (the "hub") with a search box and a short list of topics.
 * Each topic opens a short page holding only its own blocks (phone friendly).
 * This file is the ONE list of topics and of which block lives in which topic.
 * The page (manage/configuration.php), the search and the old-address jump all
 * read it, so they cannot disagree (rule #35).
 *
 * Detail: nothing was copied or rewritten. configuration.php still handles every
 * save in exactly the same way and every old address still works. The page just
 * asks settingsHubShow('<block>') before drawing each block, and draws only the
 * blocks of the chosen topic. Every block is listed in exactly one topic; the
 * guard tests/php/test-settings-hub.php derives the blocks from the page itself
 * and fails if one is missing, doubled or unknown. Secrets are never shown here:
 * the search looks only at the words below, never at stored values (rule #49).
 *
 * @see manage/configuration.php          the page and every save handler
 * @see tests/php/test-settings-hub.php   the guard (tree-derived, mutation-proven)
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * The topics, in the order shown on the hub.
 *   'cards'  block key => [label, anchor (the id of the block on the page), plain-word search terms]
 * An 'aliases' list on a block names OLD anchors that used to jump to it.
 */
const SETTINGS_HUB_TOPICS = [
    'site' => [
        'label' => 'Site status and search engines',
        'icon'  => 'bi-cone-striped',
        'blurb' => 'Maintenance mode, and whether Google and others may list each site.',
        'cards' => [
            'maintenance'       => ['System maintenance', 'card-maintenance', 'maintenance offline down closed message banner back soon'],
            'search-visibility' => ['Search engine visibility', 'search-visibility', 'google bing seo noindex robots sitemap hide crawl search engine'],
        ],
    ],
    'security' => [
        'label' => 'Sign-in and security',
        'icon'  => 'bi-shield-check',
        'blurb' => 'Bot protection, how long admins stay signed in, and a sign-in for each device.',
        'cards' => [
            'activity-log-keep' => ['Activity log: how long it is kept', 'activity-log-keep', 'activity log keep delete retention how long ip address privacy history'],
            'admin-idle'    => ['Admin sign-in length', 'admin-idle', 'idle timeout log out session expire minutes signed in admin'],
            'captcha'       => ['CAPTCHA (bot protection)', 'captcha', 'captcha bot robot spam turnstile recaptcha hcaptcha protection challenge'],
            'device-signin' => ['A sign-in for each device', 'device-signin', 'device sign in each phone key enrol sign out everywhere install'],
        ],
    ],
    'accounts' => [
        'label' => 'Accounts and sync',
        'icon'  => 'bi-person-check',
        'blurb' => 'New account behaviour, saving account changes, deletion, and settings that follow people between sites.',
        'cards' => [
            'profile-sync'    => ['New account behaviour', 'profile-sync', 'profile account sync settings follow person new accounts'],
            'cross-site-sync' => ['Settings that follow visitors between iHymns sites', 'cross-site-sync', 'cookie share theme display settings between sites alpha beta visitors'],
            'account-writes'  => ['Saving changes to people\'s accounts', 'account-writes', 'pause saving freeze read only accounts writes brake'],
            'account-deletion' => ['Account deletion', 'account-deletion', 'delete account erase grace period days remove person gdpr'],
        ],
    ],
    'content' => [
        'label' => 'Content and locking',
        'icon'  => 'bi-lock',
        'blurb' => 'Public-domain rules and the content locking switches. Membership levels and groups are on the Access page.',
        'cards' => [
            'pd-scope'       => ['Public-domain songs only', 'pd-scope', 'public domain only copyright store app review hide songs'],
            'capture-pause'  => ['Pause screenshot protection', 'capture-pause', 'screenshot recording capture protection pause emergency copyright apps hide words'],
            'pd-threshold'   => ['Public-domain suggestion', 'card-pd-threshold', 'public domain suggestion year threshold author death publication'],
            'import-approval' => ['Who may approve imported corrections', 'import-approval', 'book import correction approve second administrator review queue lyrics'],
            'feature-gating' => ['Feature gating (content locking switches)', 'feature-gating', 'content locking gating switch rules tiers membership licence access lock'],
        ],
    ],
    'email' => [
        'label' => 'Email',
        'icon'  => 'bi-envelope-at',
        'blurb' => 'How the site sends email, and step-by-step guides for each provider.',
        'cards' => [
            'email'        => ['Email service', 'card-email', 'email smtp sendgrid mailgun ses microsoft 365 google gmail send mail from address test'],
            'email-guides' => ['Step-by-step provider setup', 'card-email-guides', 'email guide instructions provider setup help microsoft graph gmail smtp'],
        ],
        'aliases' => ['email-instructions' => 'email-guides'],
    ],
    'integrations' => [
        'label' => 'Connect a service',
        'icon'  => 'bi-plug',
        'blurb' => 'Outside services the site talks to: the app gateway, QR codes and partner webhooks.',
        'cards' => [
            'intappsapi' => ['IntAppsAPI Gateway', 'card-intappsapi', 'intapps api gateway connect service key url app slug'],
            'cuercode'   => ['CueRCode QR Generator', 'card-cuercode', 'qr code cuercode generator key'],
            'webhooks'   => ['Partner webhooks', 'card-webhooks', 'webhook partner secret url events cron drain'],
        ],
    ],
    'apps' => [
        'label' => 'Apps',
        'icon'  => 'bi-phone',
        'blurb' => 'Sign in with Apple, and the links to the app stores.',
        'cards' => [
            'apple'       => ['Apple native app', 'card-apple', 'apple sign in with apple siwa team id key app id ios'],
            'native-apps' => ['Native app stores', 'card-native-apps', 'app store play store android ios install links smart banner'],
        ],
    ],
    'live' => [
        'label' => 'Live services',
        'icon'  => 'bi-broadcast-pin',
        'blurb' => 'How long a worship leader\'s Go Live session stays open when idle, and the church service extras.',
        'cards' => [
            'live-follow-idle' => ['Go Live', 'card-live-follow-idle', 'go live follow leader idle timeout minutes session close church service'],
            'church-service-extras' => ['Church service extras', 'card-church-service-extras', 'church service screen words song set list run previous next big screen projector'],
        ],
    ],
    'editor' => [
        'label' => 'Song editor',
        'icon'  => 'bi-pencil-square',
        'blurb' => 'Auto-save for the song editor.',
        'cards' => [
            'editor' => ['Song Editor', 'card-editor', 'editor autosave auto-save delay save'],
        ],
    ],
    'languages' => [
        'label' => 'Languages',
        'icon'  => 'bi-translate',
        'blurb' => 'The language list and how it is refreshed.',
        'cards' => [
            'language-registry' => ['Language registry refresh', 'card-language-registry', 'language registry refresh bcp47 iana names list update'],
        ],
    ],
];

/**
 * Which block each save/test action belongs to (action => block key). A POST
 * shows its result on that block's topic whatever address it was posted to.
 * The guard derives the handled actions from the page and fails on a gap.
 */
const SETTINGS_HUB_ACTIONS = [
    'save_email' => 'email', 'test_email' => 'email',
    'save_maintenance' => 'maintenance',
    'save_apple' => 'apple',
    'save_native_apps' => 'native-apps',
    'save_feature_gating' => 'feature-gating',
    'save_editor_autosave' => 'editor',
    'save_intappsapi' => 'intappsapi',
    'save_cuercode' => 'cuercode',
    'save_captcha' => 'captcha', 'captcha_probe' => 'captcha',
    'save_webhooks' => 'webhooks',
    'save_language_registry_refresh' => 'language-registry',
    'save_live_follow_idle' => 'live-follow-idle',
    'save_church_service_extras' => 'church-service-extras',
    'save_admin_idle' => 'admin-idle',
    'save_activity_log_keep' => 'activity-log-keep', 'undo_activity_log_keep' => 'activity-log-keep',
    'save_pd_publication_threshold' => 'pd-threshold',
    'save_search_visibility' => 'search-visibility',
    'save_pd_scope' => 'pd-scope',
    'save_capture_pause' => 'capture-pause',
    'save_cross_site_sync' => 'cross-site-sync',
    'save_profile_sync' => 'profile-sync',
    'save_device_signin' => 'device-signin',
    'save_account_deletion' => 'account-deletion',
    'save_account_writes' => 'account-writes',
    'save_import_approval' => 'import-approval',
];

/** The topic a posted action belongs to, or null when the action is unknown. */
function settingsHubTopicForAction(string $action): ?string
{
    return isset(SETTINGS_HUB_ACTIONS[$action]) ? settingsHubTopicOfCard(SETTINGS_HUB_ACTIONS[$action]) : null;
}

/** The block key that owns an old-style anchor or key, or null. */
function settingsHubCardForAnchor(string $anchor): ?string
{
    foreach (SETTINGS_HUB_TOPICS as $topic) {
        foreach ($topic['cards'] as $key => [, $a]) {
            if ($a === $anchor || $key === $anchor) {
                return $key;
            }
        }
        foreach (($topic['aliases'] ?? []) as $old => $key) {
            if ($old === $anchor) {
                return $key;
            }
        }
    }
    return null;
}

/** The topic key that holds a block key, or null. */
function settingsHubTopicOfCard(string $card): ?string
{
    foreach (SETTINGS_HUB_TOPICS as $tk => $topic) {
        if (isset($topic['cards'][$card])) {
            return $tk;
        }
    }
    return null;
}

/** Old anchor => [topic, anchor-on-the-topic-page] for the hub's jump script. */
function settingsHubAnchorMap(): array
{
    $map = [];
    foreach (SETTINGS_HUB_TOPICS as $tk => $topic) {
        foreach ($topic['cards'] as $key => [, $anchor]) {
            $map[$anchor] = [$tk, $anchor];
            $map[$key]    = [$tk, $anchor];
        }
        foreach (($topic['aliases'] ?? []) as $old => $key) {
            $map[$old] = [$tk, $topic['cards'][$key][1]];
        }
    }
    return $map;
}

/**
 * Work out which page was asked for. Pure: takes the query values, touches nothing.
 * @return array{topic:?string, query:string, unknownTopic:bool}
 */
function settingsHubResolve(array $get): array
{
    $want = isset($get['topic']) && is_string($get['topic']) ? $get['topic'] : '';
    $q    = isset($get['q']) && is_string($get['q']) ? trim($get['q']) : '';
    $q    = mb_substr($q, 0, 100);
    $topic = ($want !== '' && isset(SETTINGS_HUB_TOPICS[$want])) ? $want : null;
    return ['topic' => $topic, 'query' => $q, 'unknownTopic' => ($want !== '' && $topic === null)];
}

/** Remember the chosen topic for this request (null = the hub front page). */
function settingsHubSetCurrent(?string $topic): void
{
    $GLOBALS['_ihymnsSettingsHubTopic'] = $topic;
}

/** True when the block should be drawn on this request. */
function settingsHubShow(string $card): bool
{
    $current = $GLOBALS['_ihymnsSettingsHubTopic'] ?? null;
    return $current !== null && settingsHubTopicOfCard($card) === $current;
}

/**
 * Find blocks by plain words. Every word typed must appear somewhere in the
 * block's name, its search terms, or its topic's name. Looks at words only,
 * never at stored settings, so a secret can never appear in a result.
 *
 * @return list<array{topic:string, card:string, label:string, anchor:string, topicLabel:string}>
 */
function settingsHubSearch(string $query): array
{
    $words = preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($words === []) {
        return [];
    }
    $out = [];
    foreach (SETTINGS_HUB_TOPICS as $tk => $topic) {
        foreach ($topic['cards'] as $key => [$label, $anchor, $terms]) {
            $hay = mb_strtolower($label . ' ' . $terms . ' ' . $topic['label'] . ' ' . $topic['blurb']);
            $all = true;
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $out[] = ['topic' => $tk, 'card' => $key, 'label' => $label, 'anchor' => $anchor, 'topicLabel' => $topic['label']];
            }
        }
    }
    return $out;
}

/** The address of a topic page (optionally jumping to a block). */
function settingsHubUrl(?string $topic = null, ?string $anchor = null): string
{
    $url = '/manage/configuration';
    if ($topic !== null) {
        $url .= '?topic=' . rawurlencode($topic);
    }
    if ($anchor !== null && $anchor !== '') {
        $url .= '#' . rawurlencode($anchor);
    }
    return $url;
}
