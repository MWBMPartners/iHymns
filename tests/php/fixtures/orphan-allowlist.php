<?php

declare(strict_types=1);

/**
 * iHymns — the orphan allowlist (data for `tests/php/test-orphan-inventory.php`)
 * =============================================================================
 *
 * ELI5
 * ----
 * The orphan guard shouts when the codebase grows something nothing uses — an
 * API endpoint no screen calls, a table nothing writes, a permission nothing
 * checks. Some of those are on purpose. This file is the list of "yes, we know,
 * and here is why", and every line has to say why.
 *
 * THE RULES THIS FILE LIVES BY (enforced by the guard, not by good intentions)
 * ---------------------------------------------------------------------------
 *  1. **Name-exact.** An entry only suppresses the exact name it lists.
 *  2. **Count-exact / self-cleaning.** If an allowlisted orphan stops being an
 *     orphan — somebody finally wired the endpoint, or deleted it — the guard
 *     FAILS with "stale allowlist entry — delete it". An allowlist that can only
 *     suppress can only grow; this one can only shrink or be re-justified out
 *     loud. Copied from the proven `test-fragment-inline-scripts.php` pattern.
 *  3. **Every reason must contain an issue number (`#1234`) or the word
 *     `deliberate`** — asserted by the guard itself, so an entry cannot be added
 *     without saying something.
 *  4. **No `until` dates.** A date that passes silently is not a mechanism
 *     (rule #35); a stale entry failing the build is.
 *
 * READ THIS BEFORE ADDING AN ENTRY
 * --------------------------------
 * Adding a line here is a decision to ship something no first-party code uses.
 * That is sometimes right (a documented API surface for out-of-repo consumers, a
 * rule-#20 forward-looking table, a feature whose UI is the next batch). It is
 * usually not. The default is to wire it or delete it — endpoint, docs and
 * schema together, never one without the others.
 *
 * PROVENANCE
 * ----------
 * The initial population is the exact residue of the mechanically-derived audit
 * in `.claude/orphan-inventory-2026-07-30.md`, as re-verified by this guard's
 * own derive pass on branch `claude/wave3-fixes`. Section references below (§2.1
 * etc.) point into that document; work-item ids (X1, E1, F3 …) point into
 * `.claude/remediation-plan-2026-07-30.md` §2.
 */

return [

    /* =====================================================================
     * 1. DISPATCHED ACTIONS WITH NO FIRST-PARTY CALLER
     *
     * "No first-party caller" means: zero hits across web JS, admin JS/PHP,
     * public PHP, the service worker, appApple and appAndroid. It does NOT
     * mean "unused" — an out-of-repo API-key consumer is invisible to any
     * static scan, and the guard says so in its header.
     * ===================================================================== */
    'actions' => [

        /* ---------------------------------------------------------------
         * 1a. The admin / org JSON API-parity family — 53 actions (§2.1).
         *
         * Every one is documented in api-docs.yaml and reachable from the
         * Swagger try-it-out console at /manage/api-docs (a real, mounted,
         * entitlement-gated UI). The equivalent /manage/* pages do their own
         * direct DB work, so nothing first-party calls the JSON twins.
         *
         * KEEP, per remediation plan §5 + owner decision D1 (default A):
         * culling 53 published endpoints is the only irreversible option and
         * the one that breaks out-of-repo integrations silently. The debt is
         * now count-exact instead of invisible, which was the actual danger.
         *
         * The classifier can tell this family apart from a genuine caller:
         * `admin_refresh_iana_cldr` is NOT here, because setup-database.php
         * really does call it. That is pinned as a positive control.
         * --------------------------------------------------------------- */
        'admin_activity_log'                    => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_analytics_searches'              => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_cleanup'                         => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        /* #1741 P2-B renamed Credit People -> Musicians. The
           admin_credit_person_* action names are the shipped-Apple-contract
           back-compat ALIASES (api.php keeps them as fallthrough case
           labels into the SAME admin_musician_* body) — still dispatched,
           still nothing first-party calls either name, so both the old
           alias and the new canonical action keep an entry here. */
        'admin_credit_person_add'               => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B back-compat alias for admin_musician_add',
        'admin_credit_person_delete'            => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B back-compat alias for admin_musician_delete',
        'admin_credit_person_merge'             => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B back-compat alias for admin_musician_merge',
        'admin_credit_person_rename'            => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B back-compat alias for admin_musician_rename',
        'admin_credit_person_update'            => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B back-compat alias for admin_musician_update',
        'admin_musician_add'                    => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B canonical name (renamed from admin_credit_person_add)',
        'admin_musician_delete'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B canonical name (renamed from admin_credit_person_delete)',
        'admin_musician_merge'                  => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B canonical name (renamed from admin_credit_person_merge)',
        'admin_musician_rename'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B canonical name (renamed from admin_credit_person_rename)',
        'admin_musician_update'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30; #1741 P2-B canonical name (renamed from admin_credit_person_update)',
        'admin_data_health'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_export'                          => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_group_create'                    => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_group_delete'                    => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_group_member_add'                => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_group_member_remove'             => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_capture_exceptions'              => 'deliberate API-first surface #2418 (rule #48); web twin is manage/capture-exceptions.php; Swagger console consumer',
        'admin_capture_exception_set'           => 'deliberate API-first surface #2418 (rule #48); web twin is manage/capture-exceptions.php set; Swagger console consumer',
        'admin_capture_exception_remove'        => 'deliberate API-first surface #2418 (rule #48); web twin is manage/capture-exceptions.php remove; Swagger console consumer',
        'admin_group_capabilities_set'          => 'deliberate API-first surface #719/#2419; web twin is manage/groups.php set_capabilities; Swagger console consumer',
        'admin_group_update'                    => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_groups'                          => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        /* #1769 P4 — licence-type vocabulary CRUD API. Same D1-default-A posture
           as admin_tune / admin_tier: deliberate API-first surface, documented in
           api-docs.yaml, reachable from the Swagger try-it-out console;
           manage/licence-types.php does its own direct DB work via the SAME shared
           includes/licence_type_admin.php cores (never a fork), so nothing
           first-party calls the JSON twins yet. */
        'admin_licence_type_create'             => 'deliberate API-first surface #1769 P4; Swagger console consumer; same D1-default-A posture as the admin_tune / admin_tier families',
        'admin_licence_type_delete'             => 'deliberate API-first surface #1769 P4; Swagger console consumer; same D1-default-A posture as the admin_tune / admin_tier families',
        'admin_licence_type_toggle'             => 'deliberate API-first surface #1769 P4; Swagger console consumer; same D1-default-A posture as the admin_tune / admin_tier families',
        'admin_licence_type_update'             => 'deliberate API-first surface #1769 P4; Swagger console consumer; same D1-default-A posture as the admin_tune / admin_tier families',
        'admin_migrations_status'               => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        /* #1996 — the system-admin CREATE twin of manage/organisations.php's
           `create` case + its new guided wizard. The WEB surfaces (manual
           form + wizard) both go through /manage/organisations's own
           `create`/`wizard_create_organisation` handlers, which call the
           SAME shared core (includes/organisation_admin.php) directly —
           they do NOT call this API action, same "one endpoint, two
           audiences (native app / Swagger)" posture as its five
           admin_organisation_* siblings immediately below. */
        'admin_organisation_create'             => 'deliberate API-first surface #1996; native-app/Swagger console consumer; same D1-default-A posture as its admin_organisation_* siblings',
        'admin_organisation_delete'             => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_organisation_member_add'         => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_organisation_member_remove'      => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_organisation_member_role_change' => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_organisation_update'             => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_organisations'                   => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_pending_revisions'               => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_revision_review'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_schema_audit'                    => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_song_request_update'             => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_song_requests'                   => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbook_create'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbook_delete'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbook_delete_cascade'         => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbook_health'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbook_update'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbooks_auto_colour_fill'      => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbooks_auto_colour_reassign'  => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_songbooks_reorder'               => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_tier_create'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_tier_delete'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_tier_update'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        /* #1748 — tune admin CRUD API. Same D1-default-A posture as the
           admin_musician family (and admin_tier, immediately above):
           deliberate API-first surface, documented in api-docs.yaml,
           reachable from the Swagger try-it-out console; manage/tunes.php
           does its own direct DB work via the SAME shared
           includes/tune_admin.php cores (never a fork), so nothing
           first-party calls the JSON twins yet. */
        'admin_tune_add'                        => 'deliberate API-first surface #1748; Swagger console consumer; same D1-default-A posture as the admin_musician / admin_tier families',
        'admin_tune_delete'                     => 'deliberate API-first surface #1748; Swagger console consumer; same D1-default-A posture as the admin_musician / admin_tier families',
        'admin_tune_merge'                      => 'deliberate API-first surface #1748; Swagger console consumer; same D1-default-A posture as the admin_musician / admin_tier families',
        'admin_tune_update'                     => 'deliberate API-first surface #1748; Swagger console consumer; same D1-default-A posture as the admin_musician / admin_tier families',
        'admin_public_profile_hide'             => 'deliberate API-first surface #2300 (accounts plan W12): JSON twin of the /manage/users "Hide public page" pop-up, delegating to the SAME includes/public_profile.php core (rule #22); Swagger console consumer, same posture as the admin_user_* family',
        'admin_public_profile_reports'          => 'deliberate API-first surface #2300 (accounts plan W12 follow-up): JSON twin of the "Reports about public pages" card on /manage/users, delegating to the SAME includes/public_profile_report.php core (rule #22); Swagger console consumer, same posture as the admin_user_* family',
        'admin_public_profile_report_handle'    => 'deliberate API-first surface #2300 (accounts plan W12 follow-up): JSON twin of the "Mark handled" button on /manage/users, delegating to the SAME includes/public_profile_report.php core (rule #22); Swagger console consumer, same posture as the admin_user_* family',
        'admin_avatar_remove'                   => 'deliberate API-first surface #2300 (accounts plan W11): JSON twin of the /manage/users "Remove photo" pop-up, delegating to the SAME includes/user_avatar_admin.php core (rule #22); Swagger console consumer, same posture as the admin_user_* family',
        'admin_user_create'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_user_delete'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_user_deletion_cancel'            => 'deliberate API-first twin of the people-page button #2300; its page action cancel_deletion calls the same core',
        'admin_user_password_reset'             => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_user_rename'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_user_role_change'                => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_user_toggle_active'              => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_user_update'                     => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'admin_users'                           => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'org_admin_licence_add'                 => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'org_admin_licence_change'              => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'org_admin_licence_remove'              => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'org_admin_member_add'                  => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'org_admin_member_remove'               => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        'org_admin_member_role_change'          => 'deliberate API-first surface #719; Swagger console consumer; owner decision D1 default A, 2026-07-30',
        /* #1969 (API-coverage plan §4.1 C5, batch 1) — JSON twin of
           manage/my-ccli-report.php, delegating to the SAME shared
           includes/ccli_report.php core (rule #22) that page already uses.
           Same D1-default-A posture as the admin_musician / admin_tier /
           admin_tune / admin_licence_type families immediately above:
           deliberate API-first surface, documented in api-docs.yaml,
           reachable from the Swagger try-it-out console — the web page
           does its own direct DB work via the shared core, so nothing
           first-party calls the JSON twin yet. (Its C2/C3/C4 batch-1
           siblings — org_venues/tune/publisher_detail — are NOT listed
           here: this guard's own doc-comment-URL chain rule already
           credits them a caller via the `?action=…` mentions in this same
           commit's doc-blocks, so adding them would trip the "stale
           allowlist entry" self-cleaning check instead.) */
        'org_ccli_report'                       => 'deliberate API-first surface #1969 (API-coverage batch 1 C5); Swagger console consumer; same D1-default-A posture as the admin_musician / admin_tier / admin_tune / admin_licence_type families; manage/my-ccli-report.php does its own direct DB work via the SAME shared includes/ccli_report.php core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.2, batch 3, O1-O3) — org-admin
           self-service parity for manage/my-organisations.php's own
           idle_timeout_update / setlist_edit_audience_update / logo_upload /
           logo_remove / logo_toggle / brand_save POST handlers. Same
           D1-default-A posture as org_ccli_report immediately above:
           deliberate API-first surface, documented in api-docs.yaml,
           reachable from the Swagger try-it-out console; the web page does
           its own direct DB work / calls the SAME shared cores
           (includes/service_mode.php, includes/setlist_collab.php,
           includes/org_logo_admin.php, includes/organisation_validation.php
           — never a fork), so nothing first-party calls the JSON twins yet.
           (O4's four venue/schedule actions are NOT listed here: they are
           chain-rule-credited via the `?action=…` mentions in
           includes/venue_admin.php's own doc-block — the SAME mechanism
           org_venues/tune/publisher_detail use above — so adding them here
           would trip the "stale allowlist entry" self-cleaning check instead.) */
        'org_admin_settings_update'             => 'deliberate API-first surface #1969 (API-coverage batch 3, O1); Swagger console consumer; same D1-default-A posture as org_ccli_report; manage/my-organisations.php\'s idle_timeout_update/setlist_edit_audience_update handlers touch tblOrganisations directly (never a fork), so nothing first-party calls the JSON twin yet',
        'org_admin_logo_upload'                 => 'deliberate API-first surface #1969 (API-coverage batch 3, O2); Swagger console consumer; same D1-default-A posture as org_ccli_report; manage/my-organisations.php\'s logo_upload handler calls the SAME shared includes/org_logo_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'org_admin_logo_delete'                 => 'deliberate API-first surface #1969 (API-coverage batch 3, O2); Swagger console consumer; same D1-default-A posture as org_ccli_report; manage/my-organisations.php\'s logo_remove handler calls the SAME shared includes/org_logo_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'org_admin_logo_set_active'             => 'deliberate API-first surface #1969 (API-coverage batch 3, O2); Swagger console consumer; same D1-default-A posture as org_ccli_report; manage/my-organisations.php\'s logo_toggle handler calls the SAME shared includes/org_logo_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'org_admin_brand_update'                => 'deliberate API-first surface #1969 (API-coverage batch 3, O3); Swagger console consumer; same D1-default-A posture as org_ccli_report; manage/my-organisations.php\'s brand_save handler calls the SAME shared includes/organisation_validation.php normaliser (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4a, A1) — publisher-registry
           CRUD parity for manage/publishers.php's own create/update/delete/
           merge POST handlers. Same D1-default-A posture as the
           admin_tune_* / admin_licence_type_* families above: deliberate
           API-first surface, documented in api-docs.yaml, reachable from
           the Swagger try-it-out console; the web page does its own direct
           DB work via the SAME shared includes/publisher_admin.php cores
           (never a fork — rule #37 named this the future admin_publisher_*
           API), so nothing first-party calls the JSON twins yet. */
        'admin_publisher_create'                => 'deliberate API-first surface #1969 (API-coverage batch 4a, A1); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_licence_type families; manage/publishers.php\'s create handler calls the SAME shared includes/publisher_admin.php cores (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_publisher_update'                => 'deliberate API-first surface #1969 (API-coverage batch 4a, A1); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_licence_type families; manage/publishers.php\'s update handler calls the SAME shared includes/publisher_admin.php cores (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_publisher_delete'                => 'deliberate API-first surface #1969 (API-coverage batch 4a, A1); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_licence_type families; manage/publishers.php\'s delete handler calls the SAME shared includes/publisher_admin.php cores (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_publisher_merge'                 => 'deliberate API-first surface #1969 (API-coverage batch 4a, A1); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_licence_type families; manage/publishers.php\'s merge handler calls the SAME shared includes/publisher_admin.php cores (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4a, A2) — Work-registry CRUD
           + medley-composition API parity for manage/works.php's own
           create/update/delete handlers and its constituent-list
           reconcile. Same D1-default-A posture as the families above; the
           medley action delegates entirely to the cycle-guarded
           workMedley*() core (includes/work_admin.php, rule #45), never
           forked. The page's own #1741 P4b extra-field / external-link /
           song-membership handling stays page-only for now (see the
           "Admin — Works" api-docs.yaml tag), so it is not part of what
           these four actions cover. */
        'admin_work_create'                     => 'deliberate API-first surface #1969 (API-coverage batch 4a, A2); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_publisher families; manage/works.php\'s create handler writes the same core tblWorks columns (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_work_update'                     => 'deliberate API-first surface #1969 (API-coverage batch 4a, A2); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_publisher families; manage/works.php\'s update handler writes the same core tblWorks columns (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_work_delete'                     => 'deliberate API-first surface #1969 (API-coverage batch 4a, A2); Swagger console consumer; same D1-default-A posture as the admin_tune / admin_publisher families; manage/works.php\'s delete handler is the same DELETE (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_work_medley_replace'             => 'deliberate API-first surface #1969 (API-coverage batch 4a, A2); Swagger console consumer; same D1-default-A posture as the families above; delegates to the SAME shared workMedleyReplace() core (includes/work_admin.php, rule #45) manage/works.php\'s update action already calls, so nothing first-party calls the JSON twin yet',
        /* #1988 (API-coverage epic #1983) — Works "extras": admin_work_create/
           _update grew the #1741 P1/D5 extra fields + origin_city; these two
           are the NEW replace actions for the membership/external-links
           parts of the page's own update action that were still page-only.
           Same D1-default-A posture as the families above; both delegate
           entirely to the SAME shared cores manage/works.php's update action
           now ALSO one-line-delegates to (workSongsReplace() /
           saveExternalLinksForRow(), rule #22) — never a forked write — so
           nothing first-party calls either JSON twin yet. */
        'admin_work_members_replace'            => 'deliberate API-first surface #1988 (API-coverage epic #1983); Swagger console consumer; same D1-default-A posture as the admin_work_* family above; delegates to the SAME shared workSongsReplace() core (includes/work_admin.php, rule #22) manage/works.php\'s update action now also calls, so nothing first-party calls the JSON twin yet',
        'admin_work_external_links_replace'     => 'deliberate API-first surface #1988 (API-coverage epic #1983); Swagger console consumer; same D1-default-A posture as the admin_work_* family above; delegates to the SAME shared saveExternalLinksForRow()/loadExternalLinksForRow() cores (includes/external_link_helpers.php, rule #22) manage/works.php\'s update action already calls, so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4a, A9) — admin
           notification-broadcast API parity for manage/notifications.php's
           own 'compose' POST handler. Same D1-default-A posture as the
           families above; the row write delegates to the ONE shared
           notifyUser() (includes/notifications.php, #1638), never a second
           copy of its Environment/ExpiresAt-aware INSERT shape. */
        'admin_notification_send'               => 'deliberate API-first surface #1969 (API-coverage batch 4a, A9); Swagger console consumer; same D1-default-A posture as the families above; manage/notifications.php\'s compose handler + this action both delegate row-writing to the SAME shared includes/notifications.php notifyUser() (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4b-i, A3) — tag/theme CRUD +
           merge + canonicalisation-suggestions API parity for
           manage/tags.php's own create/update/delete/merge POST handlers
           and its inline canonicalisation-suggestions read. Same
           D1-default-A posture as the families above; every action
           delegates to the newly-extracted shared includes/tag_admin.php
           core manage/tags.php was ALSO re-pointed at in the same commit
           (never a fork) — the fuzzy scoring itself stays the pre-existing
           ONE includes/song_similarity.php scorer (#1216/#1222). */
        'admin_tag_create'                      => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A3); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_work families; manage/tags.php\'s create handler calls the SAME shared includes/tag_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_tag_update'                      => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A3); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_work families; manage/tags.php\'s update handler calls the SAME shared includes/tag_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_tag_delete'                      => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A3); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_work families; manage/tags.php\'s delete handler calls the SAME shared includes/tag_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_tag_merge'                       => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A3); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_work families; manage/tags.php\'s merge handler calls the SAME shared includes/tag_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_tag_canonical_suggestions'       => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A3); Swagger console consumer; read-only; manage/tags.php\'s inline canonicalisation-suggestions block was re-pointed at the SAME shared includes/tag_admin.php core this action calls (never a fork; scoring stays the pre-existing includes/song_similarity.php, #1216/#1222), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4b-i, A4) — catalogue
           ("Collection") CRUD + membership API parity for
           manage/catalogues.php's own add/update/delete/add_member/
           remove_member POST handlers. Same D1-default-A posture as the
           families above; every action delegates to the newly-extracted
           shared includes/catalogue_admin.php core manage/catalogues.php
           was ALSO re-pointed at in the same commit (never a fork).
           `tblCatalogues`/`tblCatalogueSongs`/the `catalogue` entity type
           stay `catalogue` internally throughout (rule #24 — the
           Catalogue→Collection relabel is UI copy only). The page's
           `marcxml_import` wizard (file-upload) is deliberately NOT
           covered by any of these five actions — see
           includes/catalogue_admin.php's doc-block. */
        'admin_catalogue_create'                => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A4); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/catalogues.php\'s add handler calls the SAME shared includes/catalogue_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_catalogue_update'                => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A4); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/catalogues.php\'s update handler calls the SAME shared includes/catalogue_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_catalogue_delete'                => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A4); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/catalogues.php\'s delete handler calls the SAME shared includes/catalogue_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_catalogue_member_add'            => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A4); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/catalogues.php\'s add_member handler calls the SAME shared includes/catalogue_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_catalogue_member_remove'         => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A4); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/catalogues.php\'s remove_member handler calls the SAME shared includes/catalogue_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4b-i, A5) — songbook-series
           CRUD + membership-reconcile API parity for
           manage/songbook-series.php's own create/update/delete POST
           handlers. Same D1-default-A posture as the families above; every
           action delegates to the newly-extracted shared
           includes/songbook_series_admin.php core
           manage/songbook-series.php was ALSO re-pointed at in the same
           commit (never a fork). The page's `marcxml_import` wizard
           (file-upload) is deliberately NOT covered by any of these three
           actions — see includes/songbook_series_admin.php's doc-block. */
        'admin_songbook_series_create'          => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A5); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/songbook-series.php\'s create handler calls the SAME shared includes/songbook_series_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_songbook_series_update'          => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A5); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/songbook-series.php\'s update handler calls the SAME shared includes/songbook_series_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_songbook_series_delete'          => 'deliberate API-first surface #1969 (API-coverage batch 4b-i, A5); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/songbook-series.php\'s delete handler calls the SAME shared includes/songbook_series_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4b-ii, A6) — BCP 47
           language-registry CRUD + junk-tag remap API parity for
           manage/languages.php's own create/update/toggle_active/delete/
           remap_tag POST handlers. Same D1-default-A posture as the
           families above; every action delegates to the newly-extracted
           shared includes/language_admin.php core manage/languages.php was
           ALSO re-pointed at in the same commit (never a fork) — the
           remap WRITE itself stays the pre-existing ONE
           includes/language_tag_audit.php languageTagRemap() core, whose
           'line-path' branch goes through lyricLinesWriteComponents(),
           never a raw UPDATE against tblLyricLines.LanguageCode (rule
           #25). The PUBLIC language reads (languages/scripts/regions/
           variants + their *_search actions) are untouched by this batch
           and already have first-party callers. */
        'admin_language_create'                 => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A6); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/languages.php\'s create handler calls the SAME shared includes/language_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_language_update'                 => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A6); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/languages.php\'s update handler calls the SAME shared includes/language_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_language_toggle'                 => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A6); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/languages.php\'s toggle_active handler calls the SAME shared includes/language_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_language_delete'                 => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A6); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/languages.php\'s delete handler calls the SAME shared includes/language_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_language_remap_tag'              => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A6); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/languages.php\'s remap_tag handler delegates to the SAME shared includes/language_admin.php preflight + the pre-existing includes/language_tag_audit.php languageTagRemap() write core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4b-ii, A7) — external-link
           type + URL-pattern registry write API parity for
           manage/external-link-types.php's edit write action,
           save_type_patterns. Same D1-default-A posture as the families
           above; delegates to the newly-extracted shared
           includes/external_link_type_admin.php core
           manage/external-link-types.php was ALSO re-pointed at in the
           same commit (never a fork).
           #1992 (owner decision A) later confirmed types ARE
           curator-mintable after all — superseding this entry's original
           "no separate create/delete, curated content only" note — and
           added a SECOND action, admin_external_link_type_create, for the
           same reason: the page's own manual "Add provider" form
           (`create_type`) AND its guided wizard (`wizard_create_type`,
           fetch()+X-Requested-With) both call the SAME
           externalLinkTypeAdminValidateNewType()/…Create() core directly
           — nothing first-party calls THIS JSON twin either, exactly the
           same D1-default-A shape as its sibling below. */
        'admin_external_link_type_save'         => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/external-link-types.php\'s save_type_patterns handler calls the SAME shared includes/external_link_type_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_external_link_type_create'       => 'deliberate API-first surface #1992 (curator-mintable types, owner decision A); Swagger console consumer; same D1-default-A posture as admin_external_link_type_save immediately above; manage/external-link-types.php\'s manual create_type form AND its guided wizard\'s wizard_create_type AJAX action both call the SAME shared includes/external_link_type_admin.php externalLinkTypeAdminValidateNewType()/Create() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 4b-ii, A8) — print-template
           CRUD + custom full-page layout API parity for
           manage/print-templates.php's own save/clone/delete/set_default/
           layout_save/layout_delete POST handlers. Same D1-default-A
           posture as the families above; the scalar-row actions delegate
           to the newly-extracted shared includes/print_template_admin.php
           core manage/print-templates.php was ALSO re-pointed at in the
           same commit (never a fork); the layout pair delegates to the
           PRE-EXISTING includes/print_custom_layout.php writer (unchanged,
           already sanitiser-gated via ihymnsSanitizeHtml($raw,'layout'),
           rule #39). The page's `import` (paste-JSON) action is
           deliberately NOT covered by any of these six actions — see
           includes/print_template_admin.php's doc-block. */
        'admin_print_template_save'             => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A8); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/print-templates.php\'s save handler calls the SAME shared includes/print_template_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_print_template_clone'            => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A8); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/print-templates.php\'s clone handler calls the SAME shared includes/print_template_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_print_template_delete'           => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A8); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/print-templates.php\'s delete handler calls the SAME shared includes/print_template_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_print_template_set_default'      => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A8); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/print-templates.php\'s set_default handler calls the SAME shared includes/print_template_admin.php core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_print_layout_save'               => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A8); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/print-templates.php\'s layout_save handler and this action both delegate to the SAME pre-existing includes/print_custom_layout.php printCustomLayoutSave() (never a fork; already sanitiser-gated, rule #39), so nothing first-party calls the JSON twin yet',
        'admin_print_layout_delete'             => 'deliberate API-first surface #1969 (API-coverage batch 4b-ii, A8); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/print-templates.php\'s layout_delete handler and this action both delegate to the SAME pre-existing includes/print_custom_layout.php printCustomLayoutDelete() (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 5, A10) — duplicate &
           counterpart song curator-workflow API parity for
           manage/duplicate-songs.php's own merge/link/unlink/rebuild/
           auto_link POST handlers (its `dismiss` action stays page-only —
           api2.php's pre-existing song_link_suggestion_dismiss already
           covers a native caller one pair at a time, so a new cluster
           action was deliberately not added). Same D1-default-A posture
           as the families above; merge/rebuild/auto_link delegate to the
           newly-extracted shared includes/duplicate_song_admin.php core
           manage/duplicate-songs.php was ALSO re-pointed at in the same
           commit (never a fork, #1218's same-official-songbook force
           guard preserved exactly); link/unlink delegate to the newly-
           extracted shared includes/song_link_admin.php per-song core
           manage/editor/api2.php's song_link_add/song_link_remove AND
           manage/duplicate-songs.php's own unlink action were ALSO
           re-pointed at in the same commit — one write implementation,
           not three. */
        'create_song'                           => 'deliberate (#2287, #2288, plan P9): the v2 song editor no longer calls it, because a new song is a draft until its first Save (create_song_from_draft); kept as the plain create-an-empty-song action for Bearer-token (native or scripted) clients and as the documented exploit example in test-editor-api-write-method.php. Remove it, with its api-docs.yaml path and those two tests, if no such client is wanted.',
        'admin_song_merge'                      => 'deliberate API-first surface #1969 (API-coverage batch 5, A10); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/duplicate-songs.php\'s merge handler calls the SAME shared includes/duplicate_song_admin.php duplicateSongMergeExecute() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_song_link'                       => 'deliberate API-first surface #1969 (API-coverage batch 5, A10); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; calls the shared includes/song_link_admin.php songLinkAdd() core pairwise for a cluster batch — a behavioural mirror of manage/editor/api2.php\'s song_link_add (api2.php itself was explicitly out of scope for this batch and keeps its own copy, see that core\'s doc-block), so nothing first-party calls the JSON twin yet',
        'admin_song_unlink'                     => 'deliberate API-first surface #1969 (API-coverage batch 5, A10); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/duplicate-songs.php\'s own unlink handler calls the SAME shared includes/song_link_admin.php songLinkRemove() core this action also calls (never a fork within this batch\'s scope; a behavioural mirror, not a re-point, of manage/editor/api2.php\'s song_link_remove — that file was out of scope), so nothing first-party calls the JSON twin yet',
        'admin_linked_details'                  => 'deliberate: #2441 plan step 11 ships the API first; the linked songs page (step 12) calls it. Remove this line when that page does.',
        'admin_linked_details_groups'           => 'deliberate: #2441 plan step 12a ships the list read first; the linked songs page (step 12d) calls it. Remove this line when that page does.',
        'admin_linked_details_apply'            => 'deliberate: #2441 plan step 11 ships the API first; the linked songs page (step 12) calls it. Remove this line when that page does.',
        'admin_linked_details_mark'             => 'deliberate: #2441 plan step 11 ships the API first; the linked songs page (step 12) calls it. Remove this line when that page does.',
        'admin_linked_details_preview'          => 'deliberate: #2441 plan step 11 ships the API first; the linked songs page (step 12) calls it. Remove this line when that page does.',
        'admin_linked_details_undo'             => 'deliberate: #2441 plan step 11 ships the API first; the linked songs page (step 12) calls it. Remove this line when that page does.',
        'admin_song_link_join'                  => 'deliberate: #2441 plan step 11 ships the API first; the linked songs page (step 12) calls it. Remove this line when that page does.',
        'admin_song_suggestions_rebuild'        => 'deliberate API-first surface #1969 (API-coverage batch 5, A10); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/duplicate-songs.php\'s rebuild handler calls the SAME shared includes/duplicate_song_admin.php duplicateSongRebuildSuggestions() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_song_auto_link'                  => 'deliberate API-first surface #1969 (API-coverage batch 5, A10); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/duplicate-songs.php\'s auto_link handler calls the SAME shared includes/duplicate_song_admin.php duplicateSongAutoLink() core, itself a thin wrapper over the pre-existing includes/tools/auto-link-hard-id-counterparts.php (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 5, A11) — deleted-song
           restore/purge API parity for manage/deleted-songs.php's own
           restore/purge POST handlers. Same D1-default-A posture as the
           families above; both delegate to the pre-existing shared
           includes/song_soft_delete.php lifecycle core the page already
           used (never a fork). Purge keeps the page's server-enforced
           type-to-confirm ceremony (`confirm` must equal `song_id`) and
           its own stricter purge_songs gate. */
        'admin_song_restore'                    => 'deliberate API-first surface #1969 (API-coverage batch 5, A11); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/deleted-songs.php\'s restore handler calls the SAME pre-existing includes/song_soft_delete.php songRestore() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_song_purge'                      => 'deliberate API-first surface #1969 (API-coverage batch 5, A11); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/deleted-songs.php\'s purge handler calls the SAME pre-existing includes/song_soft_delete.php songPurge() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 5, A13) — musician-duplicate
           dismiss/undismiss API parity for manage/musician-duplicates.php's
           own dismiss/undismiss POST handlers (admin_musician_merge already
           existed and is NOT re-added here). Same D1-default-A posture as
           the families above; both delegate to the newly-extracted shared
           includes/musician_duplicates.php cores
           manage/musician-duplicates.php was ALSO re-pointed at in the
           same commit (never a fork). */
        'admin_musician_duplicate_dismiss'      => 'deliberate API-first surface #1969 (API-coverage batch 5, A13); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musician-duplicates.php\'s dismiss handler calls the SAME shared includes/musician_duplicates.php musicianDuplicatesDismissCluster() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_musician_duplicate_undismiss'    => 'deliberate API-first surface #1969 (API-coverage batch 5, A13); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musician-duplicates.php\'s undismiss handler calls the SAME shared includes/musician_duplicates.php musicianDuplicatesUndismissPair() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 5, A14) — admin analytics
           "top songs / top books" API parity for manage/analytics.php's own
           CSV-export panels. Deliberately NOT a fork of the public
           popular_songs action (that one filters visibility/servability/
           language and has no book-level rollup — see
           includes/analytics_ingest.php's own doc-block on exactly why).
           Same D1-default-A posture as the families above; delegates to
           the newly-extracted shared includes/analytics_ingest.php reads
           manage/analytics.php was ALSO re-pointed at in the same commit
           (never a fork). */
        'admin_analytics_top'                   => 'deliberate API-first surface #1969 (API-coverage batch 5, A14); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/analytics.php\'s top_songs/top_books CSV-export panels call the SAME shared includes/analytics_ingest.php analyticsTopSongs()/analyticsTopBooks() cores (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 5, A15) — data-health
           "disconnect legacy fallbacks" write API parity for
           manage/data-health.php's own disconnect_fallbacks POST handler.
           Same D1-default-A posture as the families above; delegates to
           the newly-extracted shared includes/data_health_admin.php core
           manage/data-health.php was ALSO re-pointed at in the same commit
           (never a fork); the op allow-list (rule #20) recognises only
           'disconnect_fallbacks' today. */
        'admin_data_health_fix'                 => 'deliberate API-first surface #1969 (API-coverage batch 5, A15); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/data-health.php\'s disconnect_fallbacks handler calls the SAME shared includes/data_health_admin.php dataHealthDisconnectFallbacks() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* #1969 (API-coverage plan §4.3, batch 5, A16) — activity-log IP
           geolocation backfill API parity for manage/activity-log.php's own
           ?action=geo AJAX endpoint. Same D1-default-A posture as the
           families above; delegates to the newly-extracted shared
           includes/activity_log_geo.php core manage/activity-log.php was
           ALSO re-pointed at in the same commit (never a fork). */
        'admin_ip_geolocate'                    => 'deliberate API-first surface #1969 (API-coverage batch 5, A16); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/activity-log.php\'s ?action=geo handler calls the SAME shared includes/activity_log_geo.php activityLogGeoResolveIps() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* .claude/api-coverage-2026-08-28.md §4.3 (API-coverage batch 6a,
           A18) — API-key admin JSON parity for manage/api-keys.php's own
           management actions. Owner decision Q5 approved exposing these
           ONLY under a strict SHOW-ONCE secret discipline (see
           includes/api_keys.php's Admin CRUD section + api.php's own
           batch-6a doc-block); tests/php/test-api-coverage-batch6a.php
           proves that discipline. Same D1-default-A posture as the
           admin_publisher / admin_tag families above; every action
           delegates to the SAME shared includes/api_keys.php core
           manage/api-keys.php was ALSO re-pointed at in this same commit
           (never a fork), so nothing first-party calls the JSON twin yet. */
        'admin_api_key_create'                  => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s create action calls the SAME shared includes/api_keys.php apiKeyAdminCreate() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_api_key_toggle'                  => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s toggle action calls the SAME shared includes/api_keys.php apiKeyAdminToggle() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_api_key_delete'                  => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s delete action calls the SAME shared includes/api_keys.php apiKeyAdminDelete() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_api_key_set_limits'              => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s set_limits action calls the SAME shared includes/api_keys.php apiKeyAdminSetLimits() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_api_key_approve_request'         => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s approve_request action calls the SAME shared includes/api_keys.php apiKeyAdminRequestApprove() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_api_key_reject_request'          => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s reject_request action calls the SAME shared includes/api_keys.php apiKeyAdminRequestReject() core (never a fork), so nothing first-party calls the JSON twin yet',
        'api_key_request'                       => 'deliberate API-first surface (API-coverage batch 6a, A18, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/api-keys.php\'s self-serve request action calls the SAME shared includes/api_keys.php apiKeyAdminRequestCreate() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* .claude/api-coverage-2026-08-28.md §4.3 (API-coverage batch 6a,
           A19) — webhook admin JSON parity for manage/webhooks.php's own
           action set (EXCEPT reveal_secret — deliberately NOT ported, see
           the show-once discipline note on A18 above). manage/webhooks.php
           already delegated to includes/webhook_admin.php before this
           batch (no extraction needed) — this batch only added the API
           twin, which calls the SAME pre-existing core, never a fork. */
        'admin_webhook_create'                  => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s create action calls the SAME pre-existing includes/webhook_admin.php webhookSubscriptionCreate() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_update'                  => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s update action calls the SAME pre-existing includes/webhook_admin.php webhookSubscriptionUpdate() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_verify'                  => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s verify action calls the SAME pre-existing includes/webhook_admin.php webhookSendVerification() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_pause'                   => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s pause action calls the SAME pre-existing includes/webhook_admin.php webhookSubscriptionSetStatus() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_resume'                  => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s resume action calls the SAME pre-existing includes/webhook_admin.php webhookSubscriptionSetStatus() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_rotate_secret'           => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s rotate_secret action calls the SAME pre-existing includes/webhook_admin.php webhookSubscriptionRotateSecret() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_send_test'               => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s send_test action calls the SAME pre-existing includes/webhook_admin.php webhookEnqueueForSubscription() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_delete'                  => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s delete action calls the SAME pre-existing includes/webhook_admin.php webhookSubscriptionDelete() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_webhook_redrive'                 => 'deliberate API-first surface (API-coverage batch 6a, A19, Q5 show-once); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/webhooks.php\'s redrive action calls the SAME pre-existing includes/webhook_admin.php webhookDeliveryRedrive() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* .claude/api-coverage-2026-08-28.md §4.3 A17 (API-coverage batch
           6b) — the three MARCXML-file-upload imports the earlier
           4b-i/4b-ii batches deliberately deferred, ported once the owner
           confirmed a native-curator-app surface (Q1=yes). Each delegates
           to the shared MARCXML parse core (manage/includes/
           marcxml_admin.php, itself wrapping includes/marcxml.php) and, for
           catalogues/songbook-series, the SAME row-write core the sibling
           `admin_*_create` action already uses (never a fork). Songbooks
           has no extracted row-write core (admin_songbook_create itself
           still inlines its own INSERT — a pre-existing condition, not
           introduced by this batch), so admin_songbook_marcxml_import
           mirrors the page's own two-step INSERT+UPDATE shape instead.
           tests/php/test-api-coverage-batch6b.php proves the delegation +
           the three pages' own marcxml_import handlers staying untouched. */
        'admin_songbook_marcxml_import'         => 'deliberate API-first surface (API-coverage batch 6b, §4.3 A17); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/songbooks.php\'s marcxml_import action does the SAME uniqueness-check + INSERT + UPDATE + IL-id-mint + maintenance-hook sequence (never a fork of the MARCXML parse core), so nothing first-party calls the JSON twin yet',
        'admin_catalogue_marcxml_import'        => 'deliberate API-first surface (API-coverage batch 6b, §4.3 A17); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; delegates to the SAME shared includes/catalogue_admin.php catalogueAdminCreate() core admin_catalogue_create already uses (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_songbook_series_marcxml_import'  => 'deliberate API-first surface (API-coverage batch 6b, §4.3 A17); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; delegates to the SAME shared includes/songbook_series_admin.php songbookSeriesAdminCreate() core admin_songbook_series_create already uses (never a fork), so nothing first-party calls the JSON twin yet',

        /* .claude/api-coverage-2026-08-28.md §4.3 A17 (API-coverage batch
           6b) — after individually assessing A17's other "genuinely
           multi-step / interactive tools" (bulk-promote wizards,
           `ia-reconcile` run, `family_manifest`), this one turned out to be
           a genuinely clean single POST -> JSON-report call (unlike the
           other two, both deferred — see this batch's implementation
           report). Delegates end-to-end to the SAME pipeline
           manage/ia-reconcile.php calls (includes/ia_client.php +
           includes/ia_reconcile.php), never a forked fetch/segment/score. */
        'admin_ia_reconcile_run'                => 'deliberate API-first surface (API-coverage batch 6b, §4.3 A17); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; delegates to the SAME shared includes/ia_client.php + includes/ia_reconcile.php pipeline manage/ia-reconcile.php\'s own POST run handler calls (never a fork), so nothing first-party calls the JSON twin yet',

        /* API-coverage batch 7 (closing the last 8 `web_only:GAP-*` entries
           tests/php/test-manage-action-api-coverage.php's own mapping was
           carrying) — musician-registry grouping/relations API parity for
           manage/musicians.php's add_member/remove_member/add_relation/
           remove_relation/bulk_register_unregistered POST handlers (#1741
           P4a family, postdates the 2026-08-28 audit) + Web Push admin API
           parity for manage/notifications.php's delete/push_send/push_test
           handlers. Same D1-default-A posture as the families above. All
           five musician actions delegate to the SAME shared
           includes/musician_helpers.php cores the page uses
           (addMusicianRelation()/removeMusicianRelation()/
           removeMusicianGroupMember()/musicianBulkRegisterRemaining() — the
           last one itself extracted from the page's own inline handler in
           THIS batch, so the page was ALSO re-pointed at it, never leaving
           two copies of the transaction). The two push actions delegate to
           the SAME pre-existing includes/web_push.php webPushBroadcast()/
           webPushBuildPayload() cores manage/notifications.php's own
           push_send/push_test branches call. tests/php/
           test-api-coverage-batch7.php proves the dispatch/gate/delegation
           for all eight, and that the standing coverage guard's mapping was
           actually updated (no `GAP-*` reason left for any of them). */
        'admin_musician_member_add'             => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musicians.php\'s add_member handler calls the SAME shared includes/musician_helpers.php addMusicianRelation() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_musician_member_remove'          => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musicians.php\'s remove_member handler calls the SAME shared includes/musician_helpers.php removeMusicianGroupMember() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_musician_relation_add'           => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musicians.php\'s add_relation handler calls the SAME shared includes/musician_helpers.php addMusicianRelation() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_musician_relation_remove'        => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musicians.php\'s remove_relation handler calls the SAME shared includes/musician_helpers.php removeMusicianRelation() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_musician_bulk_register'          => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/musicians.php\'s bulk_register_unregistered handler calls the SAME newly-extracted shared includes/musician_helpers.php musicianBulkRegisterRemaining() core (the page was re-pointed at it in this same batch — never a fork), so nothing first-party calls the JSON twin yet',
        'admin_notification_delete'             => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/notifications.php\'s delete handler issues the SAME "DELETE FROM tblNotifications WHERE Id = ?" statement (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_notification_push_send'          => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/notifications.php\'s push_send handler calls the SAME pre-existing includes/web_push.php webPushBroadcast() core (never a fork), so nothing first-party calls the JSON twin yet',
        'admin_notification_push_test'          => 'deliberate API-first surface (API-coverage batch 7); Swagger console consumer; same D1-default-A posture as the admin_publisher / admin_tag families; manage/notifications.php\'s push_test handler calls the SAME pre-existing includes/web_push.php webPushBroadcast() core (never a fork), so nothing first-party calls the JSON twin yet',

        /* ---------------------------------------------------------------
         * 1b. Content-gating / licensing family — 12 (§2.2 + `tier_check`).
         *
         * The whole program is dormant behind `content_gating_enabled='0'`
         * (rule #28 A). These are the API face of it; they light up with the
         * flag, not with a new UI.
         *
         * `tier_check` was NOT in the inventory's §2.2 list of 11 — this
         * guard found it (api.php:9405; its only other mentions are prose in
         * manage/tiers.php:14 and api-docs.yaml). Recorded here as the 12th.
         *
         * `user_access` keeps its entry even after remediation X5 fixes its
         * 500 (#1670): making a broken endpoint work does not give it a
         * caller.
         * --------------------------------------------------------------- */
        'access_preset_overview'   => 'deliberate API twin of the ready-made access choices (#2419, D-132; rule #48); the Access Overview card calls the same includes/access_presets.php core directly, so nothing first-party calls the JSON twin yet',
        'access_preset_preview'    => 'deliberate API twin of the ready-made access choices (#2419, D-132; rule #48); the Access Overview card calls the same includes/access_presets.php core directly, so nothing first-party calls the JSON twin yet',
        'user_access'              => 'dormant by design, rule #28/#20; content-gating family. 500-fix is #1670 — a fix is not a caller',
        'content_access'           => 'dormant by design, rule #28/#20; content-gating family',
        'admin_restrictions'       => 'dormant by design, rule #28/#20; content-gating family',
        'admin_restriction_create' => 'dormant by design, rule #28/#20; content-gating family',
        'admin_restriction_delete' => 'dormant by design, rule #28/#20; content-gating family',
        'ccli_validate'            => 'dormant by design, rule #28/#20; content-gating family',
        'access_tiers'             => 'dormant by design, rule #28/#20; content-gating family',
        'admin_set_user_tier'      => 'dormant by design, rule #28/#20; content-gating family',
        'admin_set_user_ccli'      => 'dormant by design, rule #28/#20; content-gating family',
        'user_effective_licences'  => 'dormant by design, rule #28/#20; content-gating family',
        'licence_check'            => 'dormant by design, rule #28/#20; content-gating family',
        'tier_check'               => 'dormant by design, rule #28/#20; content-gating family. Found by THIS guard, not by the 2026-07-30 inventory — file under #1590',

        /* ---------------------------------------------------------------
         * 1c. #1511 device-code + control-token pairs — 4 (§2.4).
         * The approve side is live (device-link.js:54/65); the device side's
         * consumer is the tvOS client, which has no device-code code yet.
         * api-docs.yaml:3564/11097 already declares the family live-dormant.
         * --------------------------------------------------------------- */
        /* auth_device_code_request / _poll were here until S1 (#2333): the tvOS client now calls them
           (IHAPI/AuthDeviceCodeDecoding.swift), so the guard demanded their removal. */
        'service_control_token_mint'  => '#1511 live-dormant; documented dormant at api-docs.yaml:11097',
        'service_control_token_revoke'=> '#1511 live-dormant; documented dormant at api-docs.yaml:11097',
        /* #1791 collab-by-link — setlist_token_update / setlist_share_list /
           setlist_share_revoke WERE allowlisted here while the server (C2b)
           was ahead of the client. The share dialog (setlist.js
           renderShareDialog()) and the shared-page token-edit surface
           (initSharedSetListPage()) now call all three, so the entries were
           removed per the allowlist's own self-cleaning rule — see git log
           on this file for the commit that wired them. */

        /* ---------------------------------------------------------------
         * 1d. Misc public API, API-parity spillover — 8 (§2.5 six + 2 the
         * inventory missed).
         *
         * `scripts` (api.php) is the read side of the seed-only reference
         * table tblLanguageScripts and appears nowhere in js/, manage/,
         * includes/, appApple or appAndroid. (`regions` gained a caller and
         * was removed from this list by the self-cleaning rule.) Found by
         * THIS guard.
         * --------------------------------------------------------------- */
        'song_by_identifier'    => 'deliberate API parity; dormancy note in api-docs.yaml is remediation X7',
        /* #1741 P2-B — person_by_identifier is the shipped-Apple-contract
           back-compat alias for musician_by_identifier (same shape as the
           admin_credit_person_* / admin_musician_* pairing above). */
        'person_by_identifier'  => 'deliberate API parity; dormancy note in api-docs.yaml is remediation X7; #1741 P2-B back-compat alias for musician_by_identifier',
        'musician_by_identifier'=> 'deliberate API parity; dormancy note in api-docs.yaml is remediation X7; #1741 P2-B canonical name (renamed from person_by_identifier)',
        'songs_list'            => 'deliberate API parity; dormancy note in api-docs.yaml is remediation X7',
        /* my_organisations REMOVED from this allowlist (#1830) — it now has a
           genuine web caller: js/modules/print.js's fetchPrintOrgLogos()
           (the print `logo` block's org/logo resolution, §6.3 of the plan). */
        'songs_by_tag'         => 'deliberate API parity; superseded for the web by ?page=tag (#1637); X7 adds the yaml note',
        'song_revisions'       => 'deliberate API parity; dormancy note in api-docs.yaml is remediation X7',
        'admin_access_check'   => 'deliberate API twin (rule #48) of the /manage/access-check page, which calls the shared report builder directly; no web caller by design (#2419 phase 1)',
        'scripts'              => 'deliberate API/native parity read of the seed-only tblLanguageScripts. Found by THIS guard, not by the 2026-07-30 inventory',

        /* --------------------------------------------------------------- */
        'custom_tags' => 'deliberate native/API-parity read; only the sync twin custom_tags_sync has a web caller (user-auth.js:781). Remediation F7',

        /* ---------------------------------------------------------------
         * 1e. TEMPORARY — servers complete, UI is a scheduled batch.
         *
         * These are #1671's "a permanently untested surface that reads as
         * working" class. Each entry dies when its UI lands: wiring a caller
         * makes the entry stale and the guard fails until it is deleted.
         * That is the intended pressure, and the reason none of them carries
         * a date.
         * --------------------------------------------------------------- */
        /* F1 (devices_list / device_signout), F2 (my_song_requests) and F3
           (song_key / song_key_save) LANDED in the #1671 Batch-8 pass; their
           five entries were deleted there in the same commit, and this guard's
           stale-entry check is what proved the wiring is real rather than
           merely written — it went RED naming exactly those five the moment
           the modules referenced the action names.

           F4 (setlist_templates / setlist_template_save) has now gone the same
           way, and its two entries died here. Batch 8's refusal to build it was
           correct and its analysis was the spec: a template's whole payload is
           its slots and `user_setlists_sync` had nowhere to keep them, so a
           plan applied to a set list round-tripped and came back GONE —
           silently, and for signed-in users only. That was a SERVER problem, so
           it was fixed server-first: `tblUserSetlists.SlotsJson`
           (migrate-setlist-slots.php), the shared slot model in
           includes/setlist_templates.php, and the two missing endpoints
           (`setlist_template_update` / `_delete`) so a template is no longer
           permanent and uneditable from the screen that made it. Only then did
           the UI land.

           F6 (push_subscribe / push_unsubscribe) went the same way. Its blocker
           was not a UI at all: NOTHING HAD EVER SENT A PUSH. There was no VAPID
           keypair, no RFC 8291 payload encryption and no service-worker `push`
           handler — three missing links in a four-link chain, so the two
           endpoints were a permanently untested surface that read as working.
           Fixed by includes/web_push.php (VAPID ES256 + aes128gcm, hand-rolled
           on openssl because this project has no Composer), the service
           worker's `push` / `notificationclick` listeners, and the operator
           surface on /manage/notifications. Their two entries died here. */

        /* ---------------------------------------------------------------
         * 1f. TEMPORARY — scheduled for DELETION in remediation Batch 3.
         *
         * The plan would have let these go red as "correct pressure". They
         * are allowlisted instead so Batch 1 lands green and the debt is
         * enumerated rather than drowning the signal; the entries are
         * self-cleaning in the same direction — deleting the endpoint makes
         * the entry stale and the guard demands the entry go too, so the
         * endpoint and its allowlist line die in the same commit.
         *
         * The self-cleaning worked as designed: `user_preferences` and
         * `user_preferences_sync` were removed from api.php in #1671 F5
         * (superseded by the namespaced `user_settings`) and their two
         * entries died in the same commit — the guard's stale-entry check
         * is what forces that pairing.
         * --------------------------------------------------------------- */

        /* ---------------------------------------------------------------
         * 1g. #1770 C4/C5 — the external presentation-app driver family.
         * `service_drive` is the stable internal contract any OUT-OF-REPO
         * automation (a ProPresenter-class shim, a Companion webhook, a curl
         * loop) can drive a church's Service-Mode session through,
         * authenticated by a `tblServiceDriverKeys` credential (#1770 C1,
         * dormant schema) rather than a login — that consumer is, by
         * construction, invisible to an in-repo scan (same posture as the
         * admin/org JSON API-parity family above) and may stay allowlisted
         * indefinitely, unless a future in-repo test harness starts
         * exercising it directly.
         *
         * The self-cleaning worked as designed here too: the credential's
         * lifecycle trio (`service_driver_key_mint`/`_revoke`/`_list`) went
         * from server-only (C4) to caller'd the moment #1770 C5's
         * "Presentation-app control" admin card landed on
         * /manage/service-projection (plan §4.6) — their three entries were
         * removed in that same commit, exactly the F5/F6 pattern this
         * file's history already proves out.
         * --------------------------------------------------------------- */
        'service_drive'                         => 'deliberate API-first surface #1770 C4; out-of-repo driver-shim consumer (curl/Companion/ProPresenter-class automation), invisible to an in-repo scan by construction — same posture as the admin/org API-parity family',

        /* ---------------------------------------------------------------
         * 1h. #1860 Phase 3 — the work-identity find-or-link server core
         * landed AHEAD of its Editor2 client (deliberately — the build
         * spec's own §7 scopes the client wiring as a SEPARATE follow-up
         * build, the same "schema/core now, UI next" shape as 1g's
         * service_drive family above). All three delegate entirely to
         * includes/work_admin.php's workFindOrLinkByIdentifier() /
         * workLinkPlan() — no decision logic lives in api2.php itself.
         *
         * Self-cleaning happened the moment the Editor2 follow-up wired
         * metadata-tab.js's CCLI/ISWC commit listener + the "Part of work"
         * picker (design §3.7, #1907 Phase-5 Commit 9) — the same F5/F6/1g
         * pattern this file's history already proves out; see the removal
         * note just below.
         * --------------------------------------------------------------- */
        /* 'work_search' entry removed (#1907 Phase-5 Commit 4): it now has a real
           caller — the Structure-tab per-section Source-work picker
           (structure-tab.js) — so it is no longer an orphan.
           'song_work_autolink' / 'song_work_set' entries removed (#1907
           Phase-5 Commit 9): self-cleaning, as designed — metadata-tab.js's
           CCLI/ISWC auto-link hook (design §3.7 item 1) now calls
           api.autolinkWork(), and its manual "Part of work" picker (design
           §3.7 item 2) now calls api.setSongWork(), both via the new
           api-client.js methods. Same F5/F6/1g/1h self-cleaning pattern
           this file's history already proves out. */
        /* #1862's 'song_copyright_holder_set' temporary entry (B2 server-
           core-ahead-of-client) was HERE and has been removed — self-
           cleaning, as designed: metadata-tab.js's holder picker +
           api-client.js's setCopyrightHolder() (B3) now call it. */

        /* ---------------------------------------------------------------
         * 1i. API-coverage plan 2026-08-28, C1/X2 — Android/FireOS push
         * registration. The SAME shape as 1c's auth_device_code_request/
         * _poll pair: the server (registration endpoints + the dormant
         * includes/fcm.php sender skeleton + tblPushTokens) ships ahead of
         * its client — there is no Android/FireOS native client code in
         * this repo yet to call it (appAndroid/ has no push-registration
         * Kotlin source), exactly mirroring "the device side's consumer is
         * the tvOS client, which has no device-code code yet" above.
         * Self-cleaning, same pattern as 1c/1g/1h: once an Android/FireOS
         * client is built and calls these, this entry goes stale and the
         * guard demands its removal in that same commit.
         * --------------------------------------------------------------- */
        'fcm_register'   => 'deliberate API-first surface, API-coverage plan 2026-08-28 C1/X2; consumer = the Android/FireOS native client, which has no push-registration code in this repo yet — same posture as auth_device_code_request/_poll (§1c) ahead of the tvOS client',
        'fcm_unregister' => 'deliberate API-first surface, API-coverage plan 2026-08-28 C1/X2; consumer = the Android/FireOS native client, which has no push-registration code in this repo yet — same posture as auth_device_code_request/_poll (§1c) ahead of the tvOS client',

        /* 1j's #1266 Phase 1 trio — 'user_markup_list' / '_upsert' / '_delete'
           — was HERE and has been removed (#1266 Phase 2): self-cleaning, as
           designed. js/modules/song-markup.js now calls all three (the
           per-line/song highlight+note popover, wired from router.js's
           afterPageLoad() song branch), so they are no longer orphans. Same
           F5/F6/1g/1h/1i self-cleaning pattern this file's history already
           proves out. */
        /* ---------------------------------------------------------------
         * The singing-part review API twins (#2073, five actions).
         *
         * The review page at /manage/vocal-parts-review posts to its own
         * handlers, so nothing in this repository calls these. They exist
         * because rule #48 requires every capability to be reachable through
         * /api as well — for the native apps and for the Swagger console —
         * and each is gated on exactly the same permission the page uses.
         *
         * Same shape as the admin/org API-parity family above: caller-less in
         * this tree ON PURPOSE, not by neglect.
         * --------------------------------------------------------------- */
        'admin_vocal_suggestion_list'        => '#2073 API parity for /manage/vocal-parts-review — no first-party caller by design',
        'admin_vocal_suggestion_accept'      => '#2073 API parity for /manage/vocal-parts-review — no first-party caller by design',
        'admin_vocal_suggestion_dismiss'     => '#2073 API parity for /manage/vocal-parts-review — no first-party caller by design',
        'admin_vocal_suggestion_undo'        => '#2073 API parity for /manage/vocal-parts-review — no first-party caller by design',
        'admin_vocal_suggestion_refresh_song'=> '#2073 API parity for /manage/vocal-parts-review — no first-party caller by design',
    ],

    'tables_reader_no_writer' => [
        /* tblSongAlternativeTitles graduated OUT of this list in #1783: the
           duplicate_song endpoint (manage/editor/api2.php) now writes it via
           INSERT...SELECT when copying a song's alt titles, so it is no longer
           reader-with-no-writer. Removing the entry keeps the count exact. */
        'tblPresentationSlideOverrides' => '#2073 read by lyricLinesSnapshotDeletedEnrichment() so a delete does not lose it silently; the writer is the not-yet-built slide-override editor',
        /* 'tblSongArrangements' entry RETIRED #2296: the ProPresenter import writes it. */
        /* 'tblSongRoyaltyIds' and 'tblSongScriptureRefs' RETIRED #2520: a merge now moves their
           rows, which this scan counts as a writer. Nothing yet creates a row in either. */
        /* 'tblVocalParts' entry RETIRED #2073 commit 5: includes/vocal_parts.php
           now writes it too (vocalPartsUpsert()/vocalPartsFindOrCreate() INSERT
           and UPDATE it, vocalPartsDelete() DELETEs it), so it is no longer
           reader-with-no-writer. Same F5/F6/1g/1h/1i/1j self-cleaning pattern
           this file's history already proves out (see the retired entries
           elsewhere in this file for the worked examples). */
        /* Corrected 2026-09-07. This entry used to say catalogue rows "ship only in
           .sql/.fulldata/ihymns-full.sql". That was simply not true — that dump contained
           a CREATE TABLE for tblContentLicences and ZERO INSERTs into it, so it never
           seeded anything. The wrong note is worth calling out because it is most likely
           why that 6.9 MB file looked load-bearing for months when nothing depended on it.
           The rows really come from migrate-add-gating-facts-and-licence-types.php and
           migrate-consolidate-org-licences.php. The dump itself has now been untracked
           (#2096). The table is still genuinely reader-with-no-writer, which is what this
           allowlist entry is actually for. */
        'tblContentLicences'       => '#1668 licence-store consolidation — rows are written by the gating-facts and org-licence migrations, so a schema-only install that has not run them reads an empty catalogue',
        /* #1741 P4c entries for tblTuneAliases/tblTuneCredits/
           tblTuneExternalLinks RETIRED by #1748 — manage/tunes.php +
           includes/tune_admin.php now write all three (aliases/credits/
           links replace + the merge cascade), so they are no longer
           reader-only. Removing a stale entry here is itself asserted by
           "no stale allowlist entries in [tables_reader_no_writer]". */
        /* tblCreditPersonLinks' entry retired #1741 P2-A — the table itself
           was renamed to tblMusicianLinks and tblCreditPersonLinks became a
           back-compat VIEW (migrate-musicians-rename.php), so it no longer
           matches orphanDeriveTables()'s `CREATE TABLE` regex and dropped
           out of the reader-no-writer candidate set entirely at that point
           (P2-A was schema-only; app code still said tblCreditPersonLinks,
           reading it through the view). #1741 P2-B (this rename) then moved
           the app-code read path onto the NEW base-table name directly
           (index.php:541 / includes/pages/musician.php:288 now read
           `tblMusicianLinks` literally, not through the view) — so
           tblMusicianLinks is a real base table again as far as this
           scanner is concerned, and needs its OWN entry, below, rather than
           inheriting the retired one. */
        'tblMusicianLinks' => 'deliberate legacy fallback — index.php:541 / includes/pages/musician.php:288 read it only `if (empty($linksUnified))`, i.e. on a pre-backfill install. Dead on migrated installs BY DESIGN; #1741 P2-B renamed from tblCreditPersonLinks (originally allowlisted, then retired #1741 P2-A when the table became a view — see the note above)',
        /* tblMusicianDuplicatesDismissed's #1785 C6 entry RETIRED in C7:
           manage/musician-duplicates.php now writes it too (dismiss INSERT
           / undismiss DELETE), so it is no longer reader-with-no-writer.
           Removing the entry keeps the count exact (the same self-cleaning
           shape as the tblSongAlternativeTitles / tblTuneAliases notes
           above). */
    ],

    /* =====================================================================
     * 3. TABLES AN APP PATH WRITES THAT NOTHING READS (§3.3)
     * ===================================================================== */
    'tables_writer_no_reader' => [
        'tblLyricsConflicts'       => '#2520 a merge moves its rows to the kept song; deliberate, the screen that reads it is not built (#1066)',
        /* 'tblLyricWords' entry RETIRED #2073 commit 5: includes/vocal_parts.php's
           vocalPartsAssignWords() (the word-grain voice-assignment ingest twin,
           D2) now reads it too — `SELECT w.Id FROM tblLyricWords w JOIN
           tblLyricLines l ON l.Id = w.LineId WHERE w.Id IN (...) AND
           l.LyricsId = ?`, the ownership/IDOR check proving every word id it is
           asked to assign a voice to genuinely belongs to the lyrics version the
           caller claims — so it is no longer writer-with-no-reader. Same
           F5/F6/1g/1h/1i/1j/tblVocalParts self-cleaning pattern this file's
           history already proves out. */
        'tblLyricSyllables' => 'deliberate — per-syllable timing accrues at ingest (lyrics_ingest.php:362) for the future karaoke/sync read path; see .claude/lyrics-normalisation-strategy.md',
    ],

    /* =====================================================================
     * 4. TABLES WRITTEN THROUGH AN INTERPOLATED `{$table}` NAME
     *
     * NOT an allowlist — a resolution map, and the guard asserts the named
     * file still contains the table literal. That is what stops the map
     * rotting into a permanent excuse (rule #35: a mechanism, not a comment).
     *
     * external_link_helpers.php:202/277 writes four tbl*ExternalLinks tables
     * through an allow-list map, which no literal `INSERT INTO tblX` scan can
     * see. This false-flagged tblWorkExternalLinks in the source audit until
     * it was checked by hand (inventory §0.3).
     * ===================================================================== */
    'tables_dynamic_writers' => [
        'tblWorkExternalLinks'     => 'appWeb/public_html/includes/external_link_helpers.php',
        'tblSongExternalLinks'     => 'appWeb/public_html/includes/external_link_helpers.php',
        'tblSongbookExternalLinks' => 'appWeb/public_html/includes/external_link_helpers.php',
        /* #1741 P2-B renamed tblCreditPersonExternalLinks -> tblMusicianExternalLinks
           (app code + this map's key both moved together in the same commit). */
        'tblMusicianExternalLinks' => 'appWeb/public_html/includes/external_link_helpers.php',
    ],

    /* =====================================================================
     * 5. LABELLED ENTITLEMENTS NOTHING CHECKS (§6.3)
     *
     * `/manage/entitlements` lets an operator edit the role→entitlement map
     * at runtime. For a key nothing checks, that edit changes NOTHING, and
     * silently — the same species as #1587's nav-vs-page mismatch. What
     * actually gates these operations today is a raw ROLE test.
     *
     * NINE ENTRIES WERE REMOVED HERE BY THE #1590 TRUTH-UP (Batch 6, E1):
     * `delete_songs`, `bulk_edit_songs`, `edit_users`, `change_user_roles`,
     * `assign_global_admin`, `delete_users`, `run_db_migrate`, `run_db_backup`
     * and `run_db_restore` are now checked at their real enforcement points, so
     * an entry for any of them would be reported stale by CHECK 4's companion
     * assertion. They are gone rather than reworded — that is the self-cleaning
     * property working as designed.
     *
     * NOT here, deliberately: `access_alpha` / `access_beta`. The inventory
     * listed them as decorative; they are not. They are checked at
     * channel_gate.php:107 via a name assigned by a ternary at :92 (which a
     * literal-argument scan cannot see), behind a documented "TEMPORARILY
     * DISABLED" early `return;` at :83. The guard pins that as a positive
     * control instead of allowlisting it — an entry for a non-orphan would be
     * stale by rule 2 above.
     * ===================================================================== */
    /* ---------------------------------------------------------------------
     * ENTITLEMENTS — empty, and that is the interesting part.
     *
     * This bucket held ONE entry: `manage_org_licences`, the tenth decorative
     * permission, invisible to both the orphan inventory and remediation plan
     * §4.6 because CHECK 4 walks `$ENTITLEMENT_LABELS` keys and this one had no
     * label. Giving it a label (#1590 E2) is what surfaced it.
     *
     * It is now WIRED, so the entry is gone — removed because this list is
     * count-exact and self-cleaning, and it went red the moment the wiring
     * landed. That is the mechanism working: an allowlist that must shrink
     * cannot quietly accumulate excuses.
     *
     * The wiring took the intent from the primary source rather than a guess.
     * #462 (commit 73851b01) registered it alongside `manage_user_licences` and
     * `view_licence_audit` "so future admin UI can delegate licence edits
     * without granting full org admin". The other two got endpoints; this one
     * never did, because on /manage/organisations the licence fields share ONE
     * form and ONE UPDATE with Name/Slug/Parent/Description — there was no
     * separate handler to attach it to. Splitting the FIELDS rather than the
     * statement is what made it real, and its default roles are byte-identical
     * to `manage_organisations`, so nobody's access changed.
     *
     * The earlier reading recorded here — that wiring it would strip org owners
     * of licence editing — was wrong, and worth keeping on the record. It came
     * from assuming the target was /manage/my-organisations (the ORG OWNER's
     * self-service page, gated on `manage_own_organisation`, which deliberately
     * includes plain users). The intent was always the SITE-ADMIN page. Reading
     * the originating commit settled in minutes what inference had got backwards.
     * ------------------------------------------------------------------- */
    'entitlements' => [
    ],
];
