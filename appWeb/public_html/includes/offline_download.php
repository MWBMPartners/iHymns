<?php

declare(strict_types=1);

/**
 * iHymns — shared rules for saving songbooks for offline use (#2416)
 *
 * One place for the small decisions the offline-download replies share, so the
 * old `bulk_songs` reply and the new batch replies cannot drift apart.
 *
 * Plan: docs/plans/offline-background-download-2416.md
 * Decision record: docs/decisions/128-*.md
 */

/**
 * Cache-Control for the `bulk_songs` reply (#2416 S1, fault F1).
 *
 * The reply differs by reader once content gating is on, OR once the
 * public-domain rule is on (a restricted reader gets words-only songs, a
 * licensed reader gets everything). A shared cache keyed only on the address
 * could hand one kind of reader's copy to the other, so the reply is private
 * whenever either rule is in force. With both off the reply is identical for
 * everyone and stays shareable, as before.
 *
 * @param bool $gatingOn contentGatingEnabled()
 * @param bool $pdRuleOn pdScopeRuleOn()
 */
function offlineBulkCacheControl(bool $gatingOn, bool $pdRuleOn): string
{
    return ($gatingOn || $pdRuleOn)
        ? 'private, max-age=3600, must-revalidate'
        : 'public, max-age=3600, must-revalidate';
}
