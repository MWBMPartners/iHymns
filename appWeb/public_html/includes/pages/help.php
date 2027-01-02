<?php

/**
 * iHymns — Help Page Template
 *
 * PURPOSE:
 * In-app help and user guide. Provides instructions for using the
 * application, including accounts &amp; signing in (email, password,
 * Sign in with Apple, naming &amp; signing out signed-in devices),
 * searching, reading a song (musical key/tempo/time signature,
 * transpose/chords, sheet music, audio, compare versions, Presentation
 * mode), who sings each part (voice-part labels, echoes and rounds),
 * sharing &amp; exporting songs to projection software (incl.
 * chords travelling both ways with a ProPresenter file), favourites,
 * setlists (incl. templates &amp; service plans, sharing by link,
 * printing &amp; PDF), collections/series, Song of the Day, personal
 * stats, themes, PWA install, offline songs, following a live service
 * (Service Mode, for a congregant), Go Live (Live Follow — any
 * signed-in user hosting their own live session), notifications
 * (Web Push), requesting a song (incl. tracking your own requests),
 * keyboard shortcuts, accessibility, and — for a curator/admin — an
 * overview of the admin portal (incl. bringing songs in from other
 * worship software and an organisation's logo &amp; licences).
 *
 * Loaded via AJAX: api.php?page=help
 *
 * Last updated: 2026-09-08 — two corrections. (a) The Esc row in the
 * shortcut table had said &ldquo;Close search / modal&rdquo; ever since
 * #812 removed the header search bar; Escape has closed nothing
 * search-related since then, so it now names what Escape really does. The
 * matching row in the keyboard-shortcuts overlay
 * (js/modules/shortcuts.js) was wrong in the same way and was fixed in
 * the same change. (b) Two claims in the new &ldquo;Who Sings Each
 * Part&rdquo; topic below were checked against the code and did not hold
 * — see the note beside that topic&rsquo;s bullet list.
 * Previous update 2026-09-07 — added a &ldquo;Who Sings Each Part&rdquo;
 * topic, immediately after Reading a Song. The voice-part / echo / round
 * feature shipped with help for CURATORS only (manage/help.php's
 * &ldquo;Voice-part Suggestions&rdquo; section, which describes the review
 * queue) — a reader who opened a song and saw a &ldquo;Women&rdquo; label
 * above two lines had nothing anywhere explaining what it was. Also
 * corrected the keyboard-shortcuts overlay (js/modules/shortcuts.js) to
 * list the B key, which this page already documents.
 * Previous update 2026-09-05 — corrected the Presentation-mode bullet and
 * the shortcut table: P opens the one full-screen view (one section at a
 * time, arrow keys), and B blanks the screen while presenting.
 * Previous update 2026-08-28 — under Account &amp; Signing In, noted that
 * a signed-in device can now be given a name of its own (not just its
 * platform); under Sharing &amp; Exporting Songs, that a ProPresenter
 * export now carries a song's chords along with it; and under Admin
 * Portal, that the Song Editor can bring songs in from other worship
 * software (incl. whole ProPresenter bundles and service playlists,
 * which arrive as a ready-made set list) and that an organisation can
 * now hold more than one licence and upload its own logo.
 * Previous update 2026-08-21 (docs-sync sweep) — noted under Searching
 * that song / writer / composer / tune / place search now ignores
 * accents and curly apostrophes (searching "cafe" finds "Café", "dont"
 * finds "don't"), online and in the offline cache (#1039); and under
 * Setlists &amp; Sharing that a shared link follows the set list's own
 * expiry — once that passes the link stops serving and shows "no
 * longer shared", with nothing deleted (#1699).
 * Previous update 2026-08-11 (#91 final docs sweep) — added three topics
 * that had shipped without any in-app help: "Printing &amp; Saving as
 * PDF" (print templates, signed-in Download PDF, whole-set-list single
 * PDF, CCLI copies prompt — #1767 remainder) after Sharing &amp;
 * Exporting; "Sorting Lists" (multi-level Sort control with per-surface
 * memory + account sync — #1786) after Searching; a themes/tags-chips
 * bullet in Reading a Song (#288); and a "Print or save it" cross-link
 * under Setlists.
 * Previous update 2026-08-11 — rewrote the Setlists &amp; Sharing "Sharing"
 * topic for collab-by-link (#1791): three distinct sharing models now
 * exist (view link / edit link with a per-link "who can edit" +
 * "show my name" choice + Active-links management / email invite via
 * Collaborators), where before only the view link existed.
 * Previous update 2026-08-02 — added "Also appears in — the same hymn in
 * other songbooks" under "Find a hymn elsewhere & Works", covering the
 * public cross-book counterparts feature (#807, editor side #1608) and
 * drawing the distinction from Works (same composition) and
 * translations (same hymn, other language).
 * Previous update 2026-07-31 — covered five features that shipped with
 * server support but had no in-app help: musical key / tempo / time
 * signature (#298, wired #1671 F3) added to Reading a Song; setlist
 * templates & service plans (#301, wired #1671 F4) added under
 * Setlists & Sharing; a new Notifications topic for Web Push (#311,
 * wired #1671 F6) — written as instructions for once a site operator
 * switches it on, since no push has yet been delivered to a real
 * device; tracking your own song requests (#280, wired #1671 F2)
 * added under Requesting a song; and Signed-in devices (#1409/#1511,
 * wired #1671 F1) added under Account & Signing In. Also corrected the
 * Admin Portal topic: song deletion is now Admin/Global Admin only
 * (#1692 stage 1), not a Curator/Editor capability.
 * Previous update 2026-07-29 (v0.4001.0) — added a "Playing through a
 * setlist" topic under Setlists & Sharing (#1533): tap any song in a
 * setlist, your own or a shared one, to start a bottom playback bar
 * with Prev/Next, position, next-song title, arrow-key navigation, and
 * an exit control.
 * Previous update 2026-07-28 (v0.4000.0) added the "Sharing & exporting
 * songs" topic (#1586), which had zero coverage despite the public
 * Export ▾ menu shipping on both the song and songbook pages; also
 * pointed "Getting Started" at the footer's What's New link (#1583).
 * Previous update 2026-07-26 split the single "Following a Live
 * Service" item into two adjacent items so Service Mode (church admin
 * console, rotating venue code) and Live Follow (any signed-in user,
 * fixed personal code) can no longer be confused for one another
 * (#1577).
 */

declare(strict_types=1);

?>

<!-- ================================================================
     HELP PAGE — User guide and instructions
     ================================================================ -->
<section class="page-help" aria-label="Help and user guide">

    <h1 class="h4 mb-4">
        <i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i>
        Help &amp; User Guide
    </h1>

    <!-- Accordion-style help sections -->
    <div class="accordion accordion-help" id="help-accordion">

        <!-- Getting Started -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-getting-started"
                        aria-expanded="true"
                        aria-controls="help-getting-started">
                    <i class="fa-solid fa-rocket me-2" aria-hidden="true"></i>
                    Getting Started
                </button>
            </h2>
            <div id="help-getting-started" class="accordion-collapse collapse show" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>Welcome to <strong><?= htmlspecialchars($app["Application"]["Name"]) ?></strong> — a collection of Christian hymns and worship songs from multiple songbooks.</p>
                    <ul>
                        <li>Browse songs via the <strong>Songbooks</strong> tab in the bottom navigation</li>
                        <li>Use <strong>Search</strong> to find songs by title, lyrics, writer, or composer</li>
                        <li>Use the <strong>number pad</strong> to jump directly to a song by its hymn number</li>
                        <li>Save songs to <strong>Favourites</strong> for quick access later</li>
                        <li>Use <strong>Shuffle</strong> to discover a random song</li>
                    </ul>
                    <p class="small text-muted mb-0">
                        Curious what changed since your last visit? The version number in
                        the footer links to the <strong>What&rsquo;s New</strong> page.
                    </p>
                </div>
            </div>
        </div>

        <!-- Account & Signing In (#1402/#1470/#1477/#1479) -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-account"
                        aria-expanded="false"
                        aria-controls="help-account">
                    <i class="fa-solid fa-right-to-bracket me-2" aria-hidden="true"></i>
                    Account &amp; Signing In
                </button>
            </h2>
            <div id="help-account" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Creating an account is <strong>optional</strong> — you can browse, search, and use
                        offline features anonymously. Signing in lets your favourites, tags, set lists,
                        language and theme preferences, and personal stats follow you to every device.
                    </p>

                    <h3 class="h6">Ways to sign in</h3>
                    <ul>
                        <li><strong>Email sign-in (no password):</strong> enter your email address and we'll send a one-tap sign-in link and a 6-digit code to your inbox — use whichever arrives first, no password to remember.</li>
                        <li><strong>Username &amp; password:</strong> if you've set a password, sign in with your username and password instead. Use <em>Forgot password?</em> on the sign-in screen, then <em>Email me a link</em>, to choose a new password. If your account has no email address, a church administrator you have said may help you (Settings, under Security, <em>Who can help me back in</em>), or the iHymns team, can make you a link that works once, for one hour. Ask them to give it to you in person or in a message only you can read. You can cancel a waiting link in the same place.</li>
                        <li><strong>Sign in with Apple:</strong> always available in the iHymns app for iPhone, iPad, and Apple TV, and on the web when the site operator has switched it on. Tap <strong>Sign in with Apple</strong> and authenticate with Face&nbsp;ID, Touch&nbsp;ID, or your device passcode — Apple lets you choose whether to share your real email address or a private, forwarding &ldquo;Hide My Email&rdquo; address.</li>
                    </ul>

                    <h3 class="h6 mt-3">Linking &amp; unlinking Apple</h3>
                    <p>
                        On the web, open <strong>Settings &rarr; Security and devices</strong>. If Sign in
                        with Apple is available on this site, a <strong>Connected accounts</strong> card lets
                        you <strong>link</strong> your Apple ID to your existing account or <strong>unlink</strong>
                        it later. You can't unlink your only way of signing back in — set a password or add a
                        verified email address first if Apple is currently your sole sign-in method.
                    </p>

                    <h3 class="h6 mt-3">Signed-in devices</h3>
                    <p>
                        Open <strong>Settings &rarr; Security and devices</strong> to see a
                        <strong>Signed-in devices</strong> card listing every device currently
                        signed in to your account — handy for spotting a borrowed laptop or a
                        shared church computer you forgot to sign out of. Each row shows the
                        device's name (or platform, if it never sent one) and roughly how long
                        ago it was last used; the device you're reading this on carries a
                        <strong>This device</strong> badge.
                    </p>
                    <p>
                        Platform names like &ldquo;Chrome on Windows&rdquo; aren't always easy
                        to tell apart, so tap <strong>Rename</strong> beside any device —
                        including this one — to give it a name of your own, such as
                        &ldquo;Church iPad&rdquo; or &ldquo;My phone&rdquo;. Leave the name blank
                        to go back to the platform name.
                    </p>
                    <p class="small text-muted mb-0">
                        Tap <strong>Sign out</strong> beside any other device to end its
                        session immediately — it will need to sign in again next time. The
                        device you're reading this on has no Sign out button of its own; to end
                        your <em>own</em> current session, use the ordinary Sign Out button
                        above instead.
                    </p>

                    <h3 class="h6 mt-3">Switched off vs deleted</h3>
                    <p>
                        There are two different things that can happen to an account, and it is worth
                        knowing which is which.
                    </p>
                    <ul>
                        <li>
                            <strong>Disabled</strong> — an administrator has switched the account off.
                            You can't sign in, and anything you own becomes read-only, but
                            <em>nothing is lost</em>. Switching it back on restores everything
                            immediately, including any set lists that hadn't already reached their own
                            expiry date.
                        </li>
                        <li>
                            <strong>Deleted</strong> — your personal details are erased and the account
                            can't be switched back on. This is the one that can't be undone.
                        </li>
                    </ul>

                    <h3 class="h6 mt-3">Deleting your account</h3>
                    <p>
                        In the iHymns app for iPhone, iPad, or Apple TV, open <strong>Account &rarr; Danger
                        Zone &rarr; Delete Account</strong>. You'll be asked to confirm it's really you (your
                        password, or a one-time code emailed to you) before anything is removed. Deleting your
                        account erases your personal details, removes your favourites and your own set lists,
                        signs out every device, revokes any linked Sign in with Apple grant, and cannot be
                        undone.
                    </p>
                    <p>
                        <strong>Things you shared with other people keep working for them.</strong> If you
                        sent someone a set list link, or published a set-list template your church uses, it
                        stays visible to them &mdash; it simply becomes read-only, and your name is no longer
                        attached to it. That's deliberate: closing your account shouldn't take a service plan
                        away from somebody else halfway through a Sunday morning.
                    </p>
                    <p>
                        On the website, open <strong>Settings &rarr; Your data</strong> and choose <strong>Delete my
                        account</strong>. You can pick <strong>Delete in 30 days</strong> (where it is offered) or
                        <strong>Delete now</strong>. With <strong>Delete in 30 days</strong> you are signed out
                        everywhere straight away, your account is kept for 30 days, and signing in again before
                        then cancels the deletion. If we have your email address we send a reminder 3 days before.
                        Download your data first if you want a copy.
                    </p>
                    <p class="small text-muted mb-0">
                        If you cannot sign in at all, contact us via
                        <a href="<?= htmlspecialchars($app["Application"]["Repo"]["Issues"]["URL"]) ?>"
                           target="_blank" rel="noopener noreferrer">our GitHub repository</a>.
                    </p>
                </div>
            </div>
        </div>

        <!-- Searching -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-search"
                        aria-expanded="false"
                        aria-controls="help-search">
                    <i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>
                    Searching for Songs
                </button>
            </h2>
            <div id="help-search" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <h3 class="h6">Text Search</h3>
                    <p>Type in the search bar to find songs by title, lyrics, writer, or composer. Results appear as you type.</p>
                    <p>Accents and curly apostrophes don't matter &mdash; searching <em>cafe</em> finds &ldquo;Caf&eacute;&rdquo;, and <em>dont</em> finds &ldquo;don&rsquo;t&rdquo;. The same holds for songwriter, tune and place searches, whether you're online or using downloaded songs offline.</p>
                    <p>You can filter results by songbook using the dropdown menu.</p>

                    <h3 class="h6">Number Search</h3>
                    <p>Use the numeric keypad to jump directly to a song by its number:</p>
                    <ol>
                        <li>The songbook defaults to your <strong>Default Songbook</strong> (set in Settings), or select one from the dropdown</li>
                        <li>Enter the song number using the keypad</li>
                        <li>Press the <strong>Go</strong> button to navigate to the song</li>
                    </ol>
                    <p>The number pad is available on the Search page and via the <strong>#</strong> icon in the navigation.</p>
                    <p><strong>Keyboard users:</strong> When the number pad is open, you can type digits on your physical keyboard, press <kbd>Enter</kbd> to go, and <kbd>Backspace</kbd> to delete.</p>
                    <p><strong>Live search</strong> (showing matching songs as you type) can be enabled in Settings under <em>Live number search</em>.</p>
                </div>
            </div>
        </div>

        <!-- Sorting lists (#1786). Public multi-level list sort with per-surface
             memory + account sync. No inline <script>: this is a shared-cache
             fragment (rule #30). -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-sorting"
                        aria-expanded="false"
                        aria-controls="help-sorting">
                    <i class="fa-solid fa-arrow-down-wide-short me-2" aria-hidden="true"></i>
                    Sorting Lists
                </button>
            </h2>
            <div id="help-sorting" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Most lists of songs carry a <strong>Sort &#9662;</strong> control — the
                        <a href="/songbooks" data-navigate="songbooks">Songbooks</a> list, the songs inside a
                        songbook, your favourites, search results, and the theme, musician, tune, publisher,
                        work and identifier pages. Pick how the list is ordered — by number, title, or the
                        page's own natural order — and choose ascending or descending.
                    </p>
                    <ul>
                        <li><strong>Sort by more than one thing:</strong> add a &ldquo;then by&hellip;&rdquo; level (up to three) to break ties — for example <em>by songbook, then by number</em>.</li>
                        <li><strong>It remembers per list:</strong> the way you sort your favourites is kept separately from the way you sort search results, on this device.</li>
                        <li><strong>Synced to your account:</strong> when you're <a href="/login" data-navigate="login">signed in</a>, your sort choices follow you to every device. Anonymous users get per-device memory instead.</li>
                        <li><strong>Reset to default</strong> in the same control puts a list back to how it started.</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Reading a song -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-reading"
                        aria-expanded="false"
                        aria-controls="help-reading">
                    <i class="fa-solid fa-music me-2" aria-hidden="true"></i>
                    Reading a Song
                </button>
            </h2>
            <div id="help-reading" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>A song page gives you several ways to view and work with the music:</p>
                    <ul>
                        <li><strong>Musical key, tempo &amp; time signature:</strong> where a curator has recorded it, a badge near the top of the page shows the song's key, tempo and time signature (e.g. &ldquo;Key: Bb &middot; 96 BPM &middot; 4/4&rdquo;). If nothing appears, nobody has recorded a key for that song yet.</li>
                        <li><strong>Transpose &amp; chords:</strong> where chord data is available, raise or lower the key and the chords above the lyrics shift to match — the key badge names the key you've transposed <em>into</em>, not just an offset. Toggle chords on or off entirely.</li>
                        <li><strong>Sheet music:</strong> songs that have notation can switch to a <strong>sheet-music view</strong> to read the score.</li>
                        <li><strong>Audio playback:</strong> when a recording or tune is linked, play it back from the song page.</li>
                        <li><strong>Compare versions:</strong> when the same song appears in more than one songbook, open <strong>Compare versions</strong> to view the variants side by side.</li>
                        <li><strong>Presentation mode:</strong> tap <strong>Present</strong> (or press <kbd>P</kbd>) for a large, full-screen, one-stanza-at-a-time view suitable for projecting or reading at a distance — step through with the arrow keys, a Bluetooth foot pedal, or a swipe on a touchscreen. While presenting, press <kbd>B</kbd> (or tap <strong>Blank</strong>) to black out the screen between songs, and pick a time from the countdown menu to show a &ldquo;Service begins in&hellip;&rdquo; clock before you start.</li>
                        <li><strong>Themes &amp; tags:</strong> where a curator has themed a song, its topics show as tappable chips near the top of the page (e.g. &ldquo;Grace&rdquo;, &ldquo;Communion&rdquo;). Tap one to open a theme page listing every hymn that shares it.</li>
                        <li><strong>Previous / next:</strong> step through the songbook in number order with the <kbd>&larr;</kbd> and <kbd>&rarr;</kbd> arrow keys.</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Who sings each part (#2073) — voice parts, echoes and rounds.
             The feature shipped in 8219f456 with admin-side help only
             (manage/help.php's "Voice-part Suggestions" section, which is
             about the curator review queue). A reader opening a song and
             seeing a "Women" label above two lines had nothing at all
             explaining what it meant, so this topic covers the reader's
             half. Placed immediately after "Reading a Song" because that
             is where the labels are seen. -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-voice-parts"
                        aria-expanded="false"
                        aria-controls="help-voice-parts">
                    <i class="fa-solid fa-users me-2" aria-hidden="true"></i>
                    Who Sings Each Part
                </button>
            </h2>
            <div id="help-voice-parts" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Plenty of hymns and worship songs give different lines to different
                        groups &mdash; the women sing two lines, then the men, then everybody
                        together. Where someone has recorded that for a song, iHymns shows it
                        rather than leaving you to guess.
                    </p>
                    <?php /* Corrected 2026-09-08, before this topic was ever deployed —
                             the two bullets below were checked against the code in review
                             and both were wrong, so no reader was ever shown them. Recorded
                             here anyway so the mistakes are not repeated.

                             (1) The first bullet offered "Everyone" as one of the labels a
                             reader can see. It never appears. The group everybody sings in
                             is labelled "All" on screen: see the 'all' kind in
                             includes/vocal_parts.php, whose label is "All". "Everyone
                             sings." is only that kind's internal description, which is never
                             shown, and a song whose words say "EVERYONE:" is turned into a
                             label reading "All" by the same file's marker map.

                             (2) The Echoes bullet described the whole-line treatment (set in
                             from the margin, italics, a line down the side) and then said an
                             echo can be "a whole line, or just a few words inside a line",
                             implying one description covered both. It does not. A whole-line
                             echo gets css/app.css's .lyric-line--bg plus the run's dashed
                             .lyric-voice-run--bg border. An echo of a few words inside a
                             line is a span that gets .lyric-voice-span--bg instead: a dotted
                             underline and a small return arrow, with no indent and no line
                             down the side, because it sits in the middle of a sentence. */ ?>
                    <ul>
                        <li>
                            <strong>A small label above the lines.</strong> You&rsquo;ll see a short
                            label &mdash; &ldquo;Women&rdquo;, &ldquo;Men&rdquo;, &ldquo;All&rdquo;,
                            &ldquo;Choir&rdquo;, a singer&rsquo;s name, or both together such as
                            &ldquo;Lead: Anna Smith&rdquo; &mdash; sitting just above the run of
                            lines it applies to. These labels are shown in capitals on the page, so you
                            will see WOMEN, MEN, ALL. If several lines in a row are sung by the same
                            group, the label appears once above the whole run, not on every line.
                        </li>
                        <li>
                            <strong>Echoes.</strong> Where one group sings a short phrase and another
                            answers it back, the answering part is shown as an echo. When the echo is a
                            whole line, it is set slightly in from the margin, in italics, with a dashed
                            line down its side. When only a few words inside a line are echoed, just
                            those words are marked, with a small return arrow and a dotted underline.
                        </li>
                        <li>
                            <strong>Rounds.</strong> A round (sometimes called a canon) is where several
                            groups sing the <em>same</em> words, each starting a little later than the
                            one before. When a song has one, Presentation mode adds an extra slide
                            straight after the section it belongs to, showing which group comes in when,
                            so you can step through the order in front of a congregation.
                        </li>
                        <li>
                            <strong>Screen readers.</strong> Each run of lines is announced with who sings
                            it &mdash; &ldquo;Women&rdquo;, &ldquo;Women and Men&rdquo;, or
                            &ldquo;Women, echoed by Backing&rdquo; &mdash; so the grouping is spoken as
                            information about the song, not read out as if it were part of the words.
                        </li>
                    </ul>
                    <p class="small text-muted mb-0">
                        Not every song has this. Many older entries still carry these markings as plain
                        text inside the words themselves, left over from however the song was first typed
                        in. Curators are working through those; if you&rsquo;re an editor, you set who
                        sings what from the <strong>Who sings</strong> panel in the Song Editor by
                        choosing a role, a musician, or both (a name not yet in Musicians is added when
                        you save, with its own public page), and
                        there is a review queue of suggestions under <strong>Voice-part suggestions</strong>
                        in the admin menu.
                    </p>
                </div>
            </div>
        </div>

        <!-- Sharing & exporting songs (#1586) — the public Export ▾ menu
             (includes/partials/export-menu.php) ships on both the song
             page and the songbook page, but had zero help-page coverage
             until now. -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-export"
                        aria-expanded="false"
                        aria-controls="help-export">
                    <i class="fa-solid fa-file-export me-2" aria-hidden="true"></i>
                    Sharing &amp; Exporting Songs
                </button>
            </h2>
            <div id="help-export" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        On any song page — or a whole songbook page — open <strong>Export
                        &#9662;</strong> to download the words in the format your projection
                        software uses: ProPresenter 6, ProPresenter 7+, OpenLyrics / OpenLP,
                        OpenSong, VideoPsalm, FreeShow, Proclaim, or ChordPro (a plain
                        chord-sheet file). Your browser downloads a file that you then open
                        or import in that program.
                    </p>
                    <p>
                        <strong>Lines per slide:</strong> choose how many lines of words go on
                        each slide, or <em>Whole section</em>. At 2 lines or more you can also
                        choose what happens to a line left over: its own slide (the usual
                        choice), lines shared out evenly, or added to the last slide. A change stays
                        until you leave the page, unless you make it your usual; you can also set it in Settings,
                        under Exporting, and a church can set a default for its members.
                    </p>
                    <ul>
                        <li>For OpenLP, use the <strong>OpenLyrics / OpenLP</strong> file.
                            OpenLP 2.9.5 or later is needed for the slide breaks.
                            A whole songbook downloads as a <code>.zip</code>. Unzip it, then in OpenLP
                            choose File, Import, Song, OpenLyrics.</li>
                        <li>ChordPro does not use slides. Proclaim export is still experimental,
                            and we have not confirmed that it splits at the empty lines.</li>
                        <li>We have not yet tried these slide breaks
                            in the programs themselves, so check a song there first.</li>
                        <li>For a file you mean to bring back into iHymns, choose
                            <em>Whole section</em>: FreeShow, VideoPsalm, EasyWorship and
                            Proclaim files do not record which slides belong together.</li>
                    </ul>
                    <p>
                        Where a song has chords recorded, a <strong>ProPresenter</strong>
                        export carries them along too — ready for a stage display or monitor —
                        while the words the congregation sees stay clean and chord-free.
                    </p>
                    <p>
                        In a <strong>ProPresenter 7+</strong> file, the Author box names the writers
                        and composers, then any translators in brackets. Other details (such as
                        arrangers, subtitle, tune, key and ISWC) are in the presentation's notes. The
                        Album box is left blank unless you tick
                        <em>&ldquo;fill in the Album box&rdquo;</em> in the Export menu. A line below
                        shows what it will say, and <em>Change</em> lets you pick a style, such as
                        &ldquo;Mission Praise (MP) #1008&rdquo;, or build your own. Use it just this
                        time or save it as your usual; you can also change it in Settings, under
                        Exporting. A church can set a default for its members on My Organisations,
                        used when you have not chosen for yourself. A detail a song does not have, such as its number, is left out
                        along with its punctuation.
                    </p>
                    <p class="small text-muted mb-0">
                        If the menu opens but nothing downloads, refresh the page once — you
                        may be running an older cached version of iHymns.
                    </p>
                </div>
            </div>
        </div>

        <!-- Printing & saving as PDF (#1767 remainder). Print templates,
             signed-in Download PDF, whole-set-list single PDF, CCLI copies
             prompt. Zero print/PDF help existed before this. -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-print"
                        aria-expanded="false"
                        aria-controls="help-print">
                    <i class="fa-solid fa-print me-2" aria-hidden="true"></i>
                    Printing &amp; Saving as PDF
                </button>
            </h2>
            <div id="help-print" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        You can print a song or a whole set list on paper — or save it as a
                        <strong>PDF</strong> — without any projection software.
                    </p>
                    <h3 class="h6">Print a song</h3>
                    <p>
                        On a song page, tap <strong>Print</strong> and pick a
                        <strong>template</strong>. Curators design these templates — they decide
                        which blocks appear (title, lyrics, credits, copyright, chords, and your
                        church's own logo where one has been uploaded), the page size, and more —
                        so the printout looks the way your church likes it.
                    </p>
                    <h3 class="h6">Download PDF</h3>
                    <p>
                        <strong>Sign in</strong> to get a <strong>Download PDF</strong> button beside
                        Print in the template dialog. It builds the same layout as the printout on the
                        server and downloads a tidy PDF named after the song — no browser print dialog
                        needed. Signed out, you'll just see Print (which can still &ldquo;Save as PDF&rdquo;
                        through your browser's own print dialog).
                    </p>
                    <h3 class="h6">Set lists</h3>
                    <p>
                        Open a set list and use <strong>Print</strong>, the browser's <strong>Save as
                        PDF</strong>, or — when signed in — <strong>Download PDF</strong>, which renders
                        the <em>whole</em> set as one file: a cover page, the running order, then each
                        song's words in order.
                    </p>
                    <h3 class="h6">CCLI copy reporting</h3>
                    <p>
                        If you're signed in, your organisation holds a <strong>CCLI licence</strong>, and
                        the song carries a CCLI number, printing or downloading asks <em>how many
                        copies</em> you're making. iHymns logs them for your organisation's CCLI report
                        (<a href="/manage/ccli-report">Manage &rarr; CCLI Usage Report</a>) and adds the
                        required CCL notice to the printed footer automatically. For everyone else nothing
                        changes — there's no prompt and no footer notice.
                    </p>
                    <p class="small text-muted mb-0">
                        Songs in an <strong>unofficial songbook</strong> or a <strong>collection</strong>
                        don't have hymn numbers, so the songbook-and-number line is quietly left off their
                        printouts.
                    </p>
                </div>
            </div>
        </div>

        <!-- External Links & Works (#833 / #840) -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-external-links-works"
                        aria-expanded="false"
                        aria-controls="help-external-links-works">
                    <i class="fa-solid fa-link me-2" aria-hidden="true"></i>
                    Find a hymn elsewhere &amp; Works
                </button>
            </h2>
            <div id="help-external-links-works" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <h3 class="h6">Find this song / songbook / person elsewhere</h3>
                    <p>Every song page, songbook page and credit-person page now has a <strong>Find this … elsewhere</strong> panel listing curated links out to the rest of the web — Wikipedia, Hymnary.org, Spotify, Apple Music, YouTube, Internet Archive, IMSLP, MusicBrainz, CCLI SongSelect, VIAF and more — grouped by category (Official, Information, Read, Sheet music, Listen, Watch, Purchase, Authority, Social, Other).</p>
                    <p>A small <i class="fa-solid fa-circle-check text-success" aria-hidden="true"></i> tick beside a link means a curator has personally verified it. Each link opens in a new tab.</p>

                    <h3 class="h6 mt-3">Works — same composition across multiple songbooks</h3>
                    <p>A <strong>Work</strong> groups every version of the same composition that appears across the catalogue. So <em>Amazing Grace</em> — which exists in dozens of hymnals under slightly different titles, with different arrangements — has one Work record, and every individual song entry links back to it.</p>
                    <ul>
                        <li>Visit <code>/work/&lt;slug&gt;</code> to see every version of a Work, grouped by songbook</li>
                        <li>On any song page, the "Part of work" panel lists sibling versions you can jump to</li>
                        <li>Works can be <strong>nested</strong> — an original Work can have child Works for derivative arrangements / translations / choral versions, with unlimited depth</li>
                        <li>The optional <strong>ISWC</strong> (International Standard Musical Work Code) cross-references the Work to external royalty / catalogue platforms</li>
                    </ul>

                    <!-- Cross-book counterparts (#807 / #1608). Distinct from Works:
                         a counterpart is the SAME hymn appearing in more than one
                         songbook, not the "same composition" grouping a Work models. -->
                    <h3 class="h6 mt-3">Also appears in — the same hymn in other songbooks</h3>
                    <p>Many hymns appear in more than one songbook under their own number — <em>Amazing Grace</em> might be MP&#8209;031 in one book, SDAH&#8209;108 in another. When a curator has linked those entries as <strong>counterparts</strong>, a song page shows an <strong>“Also appears in”</strong> list so you can jump straight to the same hymn in whichever book you use.</p>
                    <ul>
                        <li>This is different from a <strong>Work</strong> (above): a Work groups <em>versions and arrangements</em> of a composition, while counterparts are the <em>same hymn</em> in different songbooks.</li>
                        <li>It is also different from a <strong>translation</strong>, which is the same hymn in another language and stays a separate song entry.</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Favourites -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-favorites"
                        aria-expanded="false"
                        aria-controls="help-favorites">
                    <i class="fa-solid fa-heart me-2" aria-hidden="true"></i>
                    Favourites
                </button>
            </h2>
            <div id="help-favorites" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>Save songs you use frequently for quick access:</p>
                    <ul>
                        <li>Tap the <i class="fa-regular fa-heart" aria-hidden="true"></i> heart icon on any song to add it to your favourites</li>
                        <li>Access your favourites from the <strong>Favourites</strong> tab in the bottom navigation</li>
                        <li>Favourites are kept on your device and persist between sessions &mdash; and when you&rsquo;re <strong>signed in</strong> they also sync automatically across all your devices, so a song you favourite on your phone shows up on your tablet too</li>
                        <li><strong>Organise with tags:</strong> add your own labels (e.g. &ldquo;Communion&rdquo;, &ldquo;Christmas&rdquo;) to a favourite from the tag <i class="fa-solid fa-tags" aria-hidden="true"></i> button, then filter the list by tag. Tags sync across devices when signed in too</li>
                        <li>Tap the filled heart <i class="fa-solid fa-heart text-danger" aria-hidden="true"></i> to remove a song from favourites</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Setlists -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-setlists"
                        aria-expanded="false"
                        aria-controls="help-setlists">
                    <i class="fa-solid fa-list-check me-2" aria-hidden="true"></i>
                    Setlists &amp; Sharing
                </button>
            </h2>
            <div id="help-setlists" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        A <strong>Setlist</strong> is an ordered list of songs for a service or rehearsal. Build one,
                        share it with the rest of the team, schedule it for a specific date, and walk through the songs
                        in order during the meeting.
                    </p>
                    <h3 class="h6">Building a setlist</h3>
                    <ul>
                        <li>Open the <strong>Setlist</strong> tab from the bottom nav.</li>
                        <li>Tap <strong>+</strong> on any song page to add it to your active setlist (or pick a specific one from the dropdown).</li>
                        <li>Drag the row handles to reorder. Long-press to remove a song.</li>
                    </ul>
                    <h3 class="h6">Templates &amp; service plans</h3>
                    <p>
                        A service usually has a shape before it has songs — welcome, songs,
                        a reading, the sermon, a closing. Save that shape as a
                        <strong>template</strong> and reuse it every week.
                    </p>
                    <ul>
                        <li>Tap <strong>From Template</strong> next to New Set List, then a template's name, to start a new setlist with those rows already labelled.</li>
                        <li>Open the new setlist's <strong>Service plan</strong> card and use each row's dropdown to choose which of your songs fills it. Rows that aren't songs (a reading, a prayer, the sermon) show as a plain label with nothing to pick.</li>
                        <li>To make your own: open a setlist you've built and tap the <i class="fa-solid fa-file-lines" aria-hidden="true"></i> &ldquo;Save as template&rdquo; icon. Each song becomes a labelled row — the row keeps the song's <em>title</em>, not the song itself, so applying the template again starts you with an empty slot rather than repeating the same song.</li>
                        <li><strong>Manage templates&hellip;</strong> in the same dropdown lets you rename or delete templates you created. You can apply a template someone has shared with you, but only its creator can change or remove it.</li>
                    </ul>
                    <h3 class="h6">Sharing</h3>
                    <p>
                        Tap the <i class="fa-solid fa-share-nodes" aria-hidden="true"></i> share icon on any of your
                        setlists to open the Share dialog. There are three ways to let someone else see or work with
                        a setlist, and you can combine them:
                    </p>
                    <ul>
                        <li>
                            <strong>View link</strong> — a short URL anyone can open, no account required. They land
                            on a read-only copy with the same songs and order; you stay the owner, and if you
                            reorder or add songs the link always shows your latest version.
                        </li>
                        <li>
                            <strong>Edit link</strong> — a longer, harder-to-guess URL that lets whoever holds it
                            reorder or remove songs directly, without needing an account of their own — handy for
                            handing planning off to a co-leader for the week. You choose, per link, whether
                            <strong>anyone with the link</strong> can edit or whether they must first
                            <strong>sign in to iHymns</strong>; your organisation may also require sign-in for every
                            edit link its members create. Both link types can optionally show your name on the
                            shared page. The dialog's <strong>Active links</strong> list shows every link you've
                            created for that setlist — how it's being used, and a <strong>Revoke</strong> button to
                            switch one off at any time.
                        </li>
                        <li>
                            <strong>Email invite</strong> — the <strong>Collaborators</strong> panel below invites one
                            specific person by email, view or edit, as described next. Unlike a share link this
                            needs the recipient to already have an iHymns account.
                        </li>
                    </ul>
                    <p class="small text-muted mb-0">
                        A shared link stays <strong>live</strong> &mdash; it always shows your current
                        set list &mdash; so it also follows the set list's own <strong>expiry date</strong>:
                        once that date passes the link stops working and shows &ldquo;no longer shared&rdquo;.
                        Nothing is deleted, and you can switch a link off yourself at any time from
                        <strong>Active links</strong>.
                    </p>
                    <h3 class="h6">Playing through a setlist</h3>
                    <p>
                        Tap any song in a setlist — your own, or one someone has shared with you — to
                        start working through it in order. A bar appears at the bottom of the screen
                        with <strong>Prev</strong> / <strong>Next</strong> buttons, your position (e.g.
                        &ldquo;3 of 12&rdquo;), and the title of the next song. The <kbd>&larr;</kbd> and
                        <kbd>&rarr;</kbd> arrow keys move you between songs too.
                    </p>
                    <p class="small text-muted mb-0">
                        Tap the <i class="fa-solid fa-xmark" aria-hidden="true"></i> on the bar to stop.
                        Your place is remembered if you reload the page — handy if the browser stumbles
                        mid-service — but starts over once you close the tab or app.
                    </p>
                    <h3 class="h6 mt-3">Print or save it</h3>
                    <p>
                        Use <strong>Print</strong> on a set list to put it on paper, the browser's
                        <strong>Save as PDF</strong> to keep a copy, or — signed in —
                        <strong>Download PDF</strong> to get the whole set as a single file (cover page,
                        running order, and every song). See <strong>Printing &amp; Saving as PDF</strong>
                        above for the full detail, including CCLI copy reporting.
                    </p>
                    <h3 class="h6 mt-3">Schedule a setlist for a date</h3>
                    <p>
                        On a setlist's detail view, tap <strong>Schedule</strong> to attach a date and time. The
                        setlist appears in the <strong>Upcoming</strong> list on your home page until that date
                        passes. Useful for planning a few weeks of services in advance and finding your way
                        back to the right one without scrolling.
                    </p>
                    <h3 class="h6">Collaborate on a setlist (signed-in users)</h3>
                    <p>
                        Sign in with an account, then on any setlist's detail page open the <strong>Collaborators</strong>
                        panel. Invite another signed-in user by email and choose whether they can
                        <strong>view</strong> the setlist or also <strong>edit</strong> it (re-order, add, and remove
                        songs) — a view-only collaborator can follow along but can't change anything. They get a
                        notification linking straight to it, and it also appears under <strong>Shared with me</strong>
                        on your Setlist tab. Removed collaborators see the setlist disappear from their Shared list
                        on next open.
                    </p>
                    <p class="small text-muted mb-0">
                        Setlists you create are saved to your account if you're signed in, or to your device
                        otherwise. Signing in later associates any device-only setlists with your account.
                    </p>
                </div>
            </div>
        </div>

        <!-- Notifications (#311, wired #1671 F6). Dormant until an operator
             generates a VAPID keypair on /manage/notifications — the card
             itself explains that state, so this topic is written as
             instructions for once it's switched on rather than a claim that
             it works today. -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-notifications"
                        aria-expanded="false"
                        aria-controls="help-notifications">
                    <i class="fa-solid fa-bell me-2" aria-hidden="true"></i>
                    Notifications
                </button>
            </h2>
            <div id="help-notifications" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Sign in, then open <strong>Settings &rarr; Notifications</strong>.
                        If your site has notifications switched on, a <strong>Notifications</strong>
                        card lets you turn them on for this device and choose which kinds you
                        want — for example <em>Announcements</em> (news, new songbooks and service
                        updates) or <em>Test notifications</em>. This is per device: turning it on
                        here only affects the device you're using.
                    </p>
                    <p class="small text-muted mb-0">
                        This is a new feature. If the card says notifications aren't switched on
                        for this site yet, your site's administrator hasn't finished setting it
                        up — there's nothing to turn on until they have. If your browser has
                        previously blocked notifications for this site, use the padlock or
                        &ldquo;i&rdquo; icon in the address bar to allow them again.
                    </p>
                </div>
            </div>
        </div>

        <!-- Following a Live Service (Service Mode) — church admin console,
             rotating venue code (#1323/#1335). Kept anchor #help-service-mode
             to preserve deep links. This item and "Go Live" immediately below
             it are DELIBERATELY split into two adjacent items (#1577) — the
             two features share a join dialog and have been mistaken for one
             another in every failed test of this feature to date. Do not
             merge them back into one item. -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-service-mode"
                        aria-expanded="false"
                        aria-controls="help-service-mode">
                    <i class="fa-solid fa-tower-broadcast me-2" aria-hidden="true"></i>
                    Following a church service
                </button>
            </h2>
            <div id="help-service-mode" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        If your church runs a <strong>church service</strong> on iHymns, a short code appears on the
                        venue's screen and changes every half-minute or so — the latest one always
                        works. Tap <strong>Join live</strong> on the home page, enter it, and
                        your screen follows the service: as the leader moves through songs and verses,
                        yours moves too. This is different from <strong>Go Live</strong> below —
                        that code comes from a person, this one comes from the screen.
                    </p>
                    <ul>
                        <li>No account is required to join — a green <strong>Following the service live</strong> bar appears at the bottom of the screen while you're connected.</li>
                        <li>Tap <strong>Leave</strong> on that bar to stop following at any time.</li>
                        <li>Following ends automatically once the service is over, or if the code's session expires.</li>
                        <li>If the church's licence is what lets you see a song while you follow, nothing of it is saved on your device: it is not kept for offline use, added to recently viewed or included in downloads, and a download already running pauses until you resume it. Songs you saved earlier stay.</li>
                        <li>If the code is refused, read the <strong>current</strong> code off the screen and try again — and make sure you're on the same iHymns site address as your church.</li>
                    </ul>
                    <p class="small text-muted mb-0">
                        Leading the service? Start and project the code from
                        <a href="/manage/service-projection">Church service screen</a>, or drive it from
                        your phone at <a href="/manage/service-lead">Lead a church service</a> — both in the
                        admin console under Live. Church admins, and people a church admin has marked
                        <strong>Service leader</strong>, can start and lead a church service.
                    </p>
                </div>
            </div>
        </div>

        <!-- Go Live — Lead Your Own Live Session (Live Follow) — any signed-in
             user, no church setup (#1268). NEW anchor, sits immediately after
             Service Mode above (#1577) so the two are read together and
             contrasted, not encountered in isolation. -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-live-follow"
                        aria-expanded="false"
                        aria-controls="help-live-follow">
                    <i class="fa-solid fa-tower-cell me-2" aria-hidden="true"></i>
                    Go Live &mdash; Lead Your Own Live Session
                </button>
            </h2>
            <div id="help-live-follow" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        <strong>Go Live</strong> lets any signed-in user broadcast the songs they
                        open, to any device that joins with their code — no church setup, no venue,
                        nothing to configure. It's ideal for a band rehearsal, a home group, or a
                        leader sharing with the AV desk.
                    </p>

                    <h3 class="h6">To lead</h3>
                    <ol>
                        <li>Sign in, open any song.</li>
                        <li>Tap <strong>Go Live</strong> in the song's button row — you'll get a
                            six-character code (this one doesn't change).</li>
                        <li>Share it; then open songs as normal — everyone following switches with
                            you. A red <strong>LIVE</strong> bar now stays pinned to the bottom of
                            every page while you're hosting — not just the song page — so you can
                            browse the app freely without losing your session.</li>
                        <li>The bar's <strong>Show code</strong> button displays a large code + QR
                            for a phone to scan; <strong>Console</strong> opens an optional panel to
                            pick a song and jump between verses/chorus without leaving the page
                            you're on.</li>
                        <li>Tap <strong>End</strong> when done.</li>
                    </ol>

                    <h3 class="h6 mt-3">To follow</h3>
                    <ol class="mb-3">
                        <li>Tap <strong>Join live</strong> on any song page (or on the home page — it accepts either kind of code), or
                            scan the leader's QR — you'll be asked to confirm before joining.</li>
                        <li>Enter the code — capitals, spaces and dashes don't matter.</li>
                        <li>A blue <strong>Following &hellip; live</strong> bar appears; tap
                            <strong>Leave</strong> to stop.</li>
                    </ol>

                    <p class="small text-muted mb-0">
                        A session auto-closes after a stretch of genuine inactivity from the leader
                        (having the app merely open doesn't count) — change how long under
                        <a href="/settings">Settings</a>, or a church admin can set an organisation-wide
                        value under Organisations. Keep the leader's screen awake all the same
                        &mdash; if it sleeps for more than a few minutes the session pauses and
                        followers may need to re-join. Signing out, or going live again (which makes
                        a new code), ends the previous session.
                    </p>
                    <p class="small text-muted mb-0 mt-2">
                        <strong>Leading a longer service &mdash; the sermon gap.</strong> When you
                        tap <strong>Go Live</strong>, choose how long to keep it live: 30 minutes,
                        1 hour, 2 hours, or until you end it &mdash; handy if a genuinely quiet
                        sermon would otherwise trip the auto-close. Changed your mind mid-service,
                        or your phone died? Tap <strong>Extend</strong> on the red LIVE bar to pick
                        again &mdash; it resets the clock too, so the full new window starts from
                        that moment. A church admin can also extend a leader's session on their
                        behalf from My Organisations. A church service doesn't need any of this &mdash;
                        it's bounded by the scheduled service's own end time, never an idle clock.
                    </p>
                    <p class="small text-muted mb-0 mt-2">
                        <strong>Everyone must be on the same iHymns web address.</strong> If you're
                        testing on two of your own devices, open the host page and the join page at
                        the <em>identical</em> address (both on the live site, or both on the same
                        test site) &mdash; a session started at one address can only be joined from
                        that same address. If you join from a different one, iHymns now tells you so
                        directly (&ldquo;That code belongs to a different iHymns environment&hellip;&rdquo;)
                        rather than just saying the code wasn't found.
                    </p>
                </div>
            </div>
        </div>

        <!-- Language filter -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-language-filter"
                        aria-expanded="false"
                        aria-controls="help-language-filter">
                    <i class="fa-solid fa-language me-2" aria-hidden="true"></i>
                    Language Filter
                </button>
            </h2>
            <div id="help-language-filter" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Pick one or more languages to <strong>show</strong> across the catalogue —
                        the rest are hidden. Untagged songbooks and untagged songs are always
                        shown, regardless of what you've selected.
                    </p>
                    <h3 class="h6">Where to set it</h3>
                    <ul>
                        <li><strong>Ad-hoc:</strong> the chip group at the top of the home page and <em>Songbooks</em> page.</li>
                        <li><strong>Persistent:</strong> the <em>Language Preferences</em> section on the <a href="/settings" data-navigate="settings">Settings</a> page.</li>
                    </ul>
                    <h3 class="h6">What it filters</h3>
                    <ul>
                        <li><strong>Songbook tiles</strong> on the home grid + <em>Songbooks</em> page.</li>
                        <li><strong>Search results</strong> — songs in unselected languages don't appear.</li>
                        <li><strong>Song lists</strong> inside a songbook detail page.</li>
                        <li><strong>Popular songs</strong> + <strong>recently viewed</strong> blocks on the home page.</li>
                    </ul>
                    <h3 class="h6">Sync across devices</h3>
                    <p>
                        If you're <a href="/login" data-navigate="login">signed in</a>, your
                        choice saves to your account and follows you to every device — the
                        web app, the iOS / iPadOS / tvOS / Android / Fire OS native apps.
                        Anonymous users get per-device persistence via local storage.
                    </p>
                    <p class="small text-muted mb-0">
                        Matching uses the primary language subtag — picking <code>en</code>
                        matches <code>en</code>, <code>en-GB</code>, <code>en-US</code>, etc.
                        The filter only appears when the catalogue spans at least two
                        distinct languages — until then, it stays hidden because there's
                        nothing to filter.
                    </p>
                </div>
            </div>
        </div>

        <!-- Themes & Accessibility -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-themes"
                        aria-expanded="false"
                        aria-controls="help-themes">
                    <i class="fa-solid fa-palette me-2" aria-hidden="true"></i>
                    Themes &amp; Accessibility
                </button>
            </h2>
            <div id="help-themes" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>Customise the appearance to suit your needs:</p>
                    <ul>
                        <li><strong>Light Mode:</strong> Clean, bright interface ideal for well-lit environments</li>
                        <li><strong>Dark Mode:</strong> Darker colours, easier on the eyes in low light</li>
                        <li><strong>High Contrast:</strong> Enhanced visibility for colour vision deficiencies — uses patterns and distinct colour pairings</li>
                        <li><strong>System:</strong> Automatically matches your device's light/dark preference</li>
                    </ul>
                    <p>Access themes via the <i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i> icon in the top bar, or in <strong>Settings</strong>.</p>
                    <p>Additional accessibility options in Settings include adjustable font size, reduced motion, reduced transparency, and <strong>Emphasise Links</strong> (gives in-text links an accent colour and an underline, for anyone who wants links to stand out more than the site's normal muted styling).</p>
                </div>
            </div>
        </div>

        <!-- Installing as App -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-install"
                        aria-expanded="false"
                        aria-controls="help-install">
                    <i class="fa-solid fa-mobile-screen-button me-2" aria-hidden="true"></i>
                    Installing as an App
                </button>
            </h2>
            <div id="help-install" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p><?= htmlspecialchars($app["Application"]["Name"]) ?> can be installed as a standalone app on your device:</p>
                    <ul>
                        <li><strong>Android (Chrome):</strong> Tap the install banner or use the browser menu &rarr; "Add to Home Screen"</li>
                        <li><strong>iOS (Safari):</strong> Tap the Share button <i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> &rarr; "Add to Home Screen"</li>
                        <li><strong>Desktop (Chrome/Edge):</strong> Click the install icon in the address bar or use the browser menu</li>
                    </ul>
                    <p>Once installed, the app opens in its own window and works offline with cached content.</p>
                </div>
            </div>
        </div>

        <!-- Offline Songs -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-offline"
                        aria-expanded="false"
                        aria-controls="help-offline">
                    <i class="fa-solid fa-cloud-arrow-down me-2" aria-hidden="true"></i>
                    Offline Songs
                </button>
            </h2>
            <div id="help-offline" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>Download songs for offline access so you can use iHymns without an internet connection:</p>
                    <ul>
                        <li>Go to <strong>Settings</strong> &rarr; <strong>Offline Songs</strong></li>
                        <li>Download individual songbooks or tap <strong>Download All Songbooks</strong> to save the whole catalogue at once</li>
                        <li>Downloads continue if you move to another page in iHymns, while iHymns stays open. If you close it, the download carries on next time you open iHymns</li>
                        <li>Estimated storage sizes are shown for each songbook</li>
                    </ul>
                    <p>Songs you view are also automatically cached for offline use (but not while a church service you follow is what opens them &mdash; see <em>Following a Live Service</em>). The <strong>Popular Songs</strong> section on the home page works offline using your local viewing history.</p>
                    <p><strong>Auto-update:</strong> Enable <em>Auto-update offline songs</em> in Settings to keep your saved songs up to date when connected.</p>
                </div>
            </div>
        </div>

        <!-- Default Songbook -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-default-songbook"
                        aria-expanded="false"
                        aria-controls="help-default-songbook">
                    <i class="fa-solid fa-book me-2" aria-hidden="true"></i>
                    Default Songbook
                </button>
            </h2>
            <div id="help-default-songbook" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>Set a default songbook in <strong>Settings</strong> to streamline navigation:</p>
                    <ul>
                        <li><strong>Number search:</strong> The keypad pre-selects your default songbook automatically</li>
                        <li><strong>Quick-jump:</strong> Type a song number from any page to navigate directly (no songbook picker needed)</li>
                        <li><strong>Shuffle:</strong> Your default songbook is highlighted in the shuffle modal</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Keyboard Shortcuts -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-shortcuts"
                        aria-expanded="false"
                        aria-controls="help-shortcuts">
                    <i class="fa-solid fa-keyboard me-2" aria-hidden="true"></i>
                    Keyboard Shortcuts
                </button>
            </h2>
            <div id="help-shortcuts" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col">Shortcut</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr><td><kbd>?</kbd></td><td>Show full keyboard shortcuts overlay</td></tr>
                            <tr><td><kbd>/</kbd> or <kbd>Ctrl+K</kbd></td><td>Open search</td></tr>
                            <tr><td><kbd>#</kbd></td><td>Open number pad</td></tr>
                            <?php /* Corrected 2026-09-08. This row used to read
                                     &ldquo;Close search / modal&rdquo;. Escape has not closed
                                     anything to do with search since #812 removed the header
                                     search bar &mdash; search is a page of its own now, and
                                     you leave it by navigating away. What Escape actually
                                     does today is close the keyboard-shortcuts overlay
                                     (js/app.js), close a Bootstrap pop-up such as the number
                                     pad, and leave Presentation mode
                                     (js/modules/present-mode.js). */ ?>
                            <tr><td><kbd>Esc</kbd></td><td>Close the shortcuts overlay, a pop-up window, or Presentation mode</td></tr>
                            <tr><td><kbd>F</kbd></td><td>Toggle favourite (on song page)</td></tr>
                            <tr><td><kbd>P</kbd></td><td>Presentation mode (one section at a time, with arrow-key navigation)</td></tr>
                            <tr><td><kbd>B</kbd></td><td>Blank the screen while presenting</td></tr>
                            <tr><td><kbd>&larr;</kbd></td><td>Previous song</td></tr>
                            <tr><td><kbd>&rarr;</kbd></td><td>Next song</td></tr>
                        </tbody>
                    </table>
                    <p class="small text-muted mb-0">
                        Shortcuts can be disabled in <strong>Settings → Accessibility</strong>.
                    </p>
                </div>
            </div>
        </div>

        <!-- Practice Mode -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-practice"
                        aria-expanded="false"
                        aria-controls="help-practice">
                    <i class="fa-solid fa-graduation-cap me-2" aria-hidden="true"></i>
                    Practice / Memorisation Mode
                </button>
            </h2>
            <div id="help-practice" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        On any song page, tap <strong>Practice</strong> to cycle through
                        three modes for learning hymns by heart:
                    </p>
                    <ul class="mb-0">
                        <li><strong>Full</strong> — normal lyrics.</li>
                        <li><strong>Dimmed</strong> — lyrics faded; hover or tap a line for a quick glance.</li>
                        <li><strong>Hidden</strong> — every line masked; tap individual lines to reveal as hints.</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Request a song -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-request"
                        aria-expanded="false"
                        aria-controls="help-request">
                    <i class="fa-solid fa-lightbulb me-2" aria-hidden="true"></i>
                    Requesting a song
                </button>
            </h2>
            <div id="help-request" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Can't find a hymn? Submit it via
                        <a href="/request" data-navigate="request">Request a Song</a>.
                        You'll get a tracking number; our curators triage submissions in
                        their admin queue.
                    </p>
                    <h3 class="h6">Tracking your requests</h3>
                    <p class="mb-0">
                        Signed in when you submit? A <strong>Your requests</strong> section
                        appears below the form listing everything you've sent, each with a
                        status (<em>Pending</em>, <em>Reviewed</em>, <em>Added</em>, or
                        <em>Declined</em>) and, once a song has been added, a link straight
                        to it. Signed out, you'll see a sign-in prompt there instead — a
                        request sent while signed out can't be linked back to your account
                        afterwards, even if you sign in later.
                    </p>
                </div>
            </div>
        </div>

        <!-- Song of the Day -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-song-of-the-day"
                        aria-expanded="false"
                        aria-controls="help-song-of-the-day">
                    <i class="fa-solid fa-calendar-day me-2" aria-hidden="true"></i>
                    Song of the Day
                </button>
            </h2>
            <div id="help-song-of-the-day" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        The home page features a <strong>Song of the Day</strong> — a single hymn highlighted
                        for everyone each day. It's a quick way to discover something outside your usual
                        favourites. Tap it to open the full song.
                    </p>
                </div>
            </div>
        </div>

        <!-- Collections, Series & related browsing -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-browsing"
                        aria-expanded="false"
                        aria-controls="help-browsing">
                    <i class="fa-solid fa-layer-group me-2" aria-hidden="true"></i>
                    Collections, Series &amp; Related Pages
                </button>
            </h2>
            <div id="help-browsing" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <h3 class="h6">Collections</h3>
                    <p>
                        A <strong>Collection</strong> is a curated grouping of songs drawn from across
                        different songbooks — for example a themed set for a season or topic. Browse the
                        collections to find ready-made groupings rather than hunting song by song.
                    </p>

                    <h3 class="h6 mt-3">Songbook Series &amp; parent songbooks</h3>
                    <p>
                        Related songbooks can be grouped into a <strong>Series</strong>, and a songbook can
                        have a <strong>parent</strong> songbook (for example, a regional edition under a
                        master hymnal). These relationships let you move between related books, and
                        editions of the same hymnal stay grouped together.
                    </p>
                    <p>
                        Some songbooks are flagged <strong>unofficial</strong> — curated groupings rather
                        than published hymnals. They appear alongside official songbooks with an
                        <em>Unofficial</em> badge beside their abbreviation so you can tell them apart.
                    </p>

                    <h3 class="h6 mt-3">Tune, identifier, and musician pages</h3>
                    <ul class="mb-0">
                        <li><strong>Tune pages</strong> (<code>/tune/&lt;slug&gt;</code>) list every hymn that shares a particular tune, so you can find different texts sung to the same melody.</li>
                        <li><strong>ISWC pages</strong> (<code>/iswc/&lt;code&gt;</code>) gather all entries that share an International Standard Musical Work Code — the same underlying composition across songbooks.</li>
                        <li><strong>CCLI pages</strong> (<code>/ccli/&lt;number&gt;</code>) resolve a CCLI song number the same way, gathering every entry that carries it.</li>
                        <li><strong>ISRC pages</strong> (<code>/isrc/&lt;code&gt;</code>) resolve an International Standard Recording Code. A recording can be shared across songbooks, so — like ISWC and CCLI — this can list multiple songs, grouped by songbook.</li>
                        <li><strong>BOWI pages</strong> (<code>/bowi/&lt;id&gt;</code>) resolve a Best Open Work Identifier to its single Work record — unlike the identifiers above, there's no song list here.</li>
                        <li><strong>IPI pages</strong> (<code>/ipi/&lt;number&gt;</code>) and <strong>ISNI pages</strong> (<code>/isni/&lt;id&gt;</code>) resolve to the musician they belong to, rather than to a song or work.</li>
                        <li><strong>Person pages</strong> show a writer's or composer's biography and every song they wrote, composed, translated, or arranged. Tap a credited name on any song to open their page.</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Personal Stats -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-stats"
                        aria-expanded="false"
                        aria-controls="help-stats">
                    <i class="fa-solid fa-chart-simple me-2" aria-hidden="true"></i>
                    Personal Stats
                </button>
            </h2>
            <div id="help-stats" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>
                        Visit <a href="/stats" data-navigate="stats">/stats</a> to see your own listening
                        and viewing activity — songs you've viewed most, songbooks you reach for, and how
                        your usage has built up over time. Your stats are personal to you and, when you're
                        signed in, follow you across devices.
                    </p>
                </div>
            </div>
        </div>

        <!-- Admin portal overview -->
        <div class="accordion-item">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#help-admin"
                        aria-expanded="false"
                        aria-controls="help-admin">
                    <i class="fa-solid fa-user-shield me-2" aria-hidden="true"></i>
                    Admin Portal (editors &amp; admins)
                </button>
            </h2>
            <div id="help-admin" class="accordion-collapse collapse" data-bs-parent="#help-accordion">
                <div class="accordion-body">
                    <p>If you're a <em>Curator/Editor</em>, <em>Admin</em>, or <em>Global Admin</em>, you have access to the portal at <a href="/manage/">/manage/</a> (or the alias <a href="/admin/">/admin/</a>).</p>
                    <ul class="mb-2">
                        <li><strong>Song Editor</strong> — edit lyrics, chords, arrangement, metadata, tags; multi-select bulk verify and tag; auto-saves as you go. You can also bring songs in from other worship software, including a whole <strong>ProPresenter</strong> bundle or a service playlist (which arrives ready-made as a set list) — a song's chords come along with it, and travel back out again the same way when you export to ProPresenter. A <em>Curator/Editor</em> and above can delete a song; deleting is recoverable — the song moves to a review queue and can be restored, and only an <strong>Admin</strong> can then remove it permanently.</li>
                        <li><strong>User Management</strong> — create, edit roles, deactivate.</li>
                        <li><strong>Organisations</strong> — for a church or group with its own admin area: upload a logo (it can then appear on printed song sheets and PDFs, the app header for signed-in members, the live projection screen, and shared set-list preview pictures) and record one or more licences — for example a words licence and a separate music licence — each with its own number and expiry date.</li>
                        <li><strong>Analytics</strong> — top songs / searches / logins over 7, 30, 90 days; CSV export.</li>
                        <li><strong>Song Requests</strong> — triage user-submitted requests.</li>
                        <li><strong>Role Permissions</strong> — grant/revoke individual capabilities by role.</li>
                        <li><strong>Database Setup</strong> — install schema, migrate, backup, restore.</li>
                        <li><strong>Help &amp; Guides</strong> — a plain-English reference at <a href="/manage/help">/manage/help</a> covering the admin surfaces, including the org-admin area, the activity log, the bulk migration runner, and the public API.</li>
                    </ul>
                    <p class="small text-muted mb-2">
                        Permissions are assigned by role. Each feature is unlocked for the roles that
                        need it (for example, editing songs or viewing analytics), and a global admin
                        can adjust which role holds which permission at
                        <a href="/manage/entitlements">Role Permissions</a>.
                    </p>
                    <p class="small text-muted mb-0">
                        The public API is documented in <a href="/api-docs.yaml">a single reference file</a>,
                        with the same validation rules and audit trail as the web admin. The native
                        clients (Apple, Android, Fire OS) are in-progress and will consume the
                        same API as they mature.
                    </p>
                </div>
            </div>
        </div>

    </div>

    <!-- ============================================================
         SUGGEST A MISSING SONG — CTA to the dedicated form page (#656)
         The actual submission form lives at /request where it
         has the page to itself, supports offline queueing, and returns
         a tracking-id reference. We keep a card here so help-page
         readers still see the feature exists.
         ============================================================ -->
    <div class="card mb-3 mt-4">
        <div class="card-body">
            <?php /* a11y audit L4 (WCAG 1.3.1, 2026-08-30): was a literal <h5>
                     — a heading-level skip (the preceding context was h3,
                     inside the last accordion item's subsections). This card
                     is a SIBLING of the accordion (not nested inside it), so
                     <h2> — matching the accordion items' own level — is the
                     correct next level; the `h5` CLASS keeps the same small
                     visual size. */ ?>
            <h2 class="h5">
                <i class="fa-solid fa-paper-plane me-2" aria-hidden="true"></i>
                Suggest a Missing Song
            </h2>
            <p class="text-muted small mb-3">
                Can't find a song? Let us know and we'll try to add it.
                You can also reach this from the &ldquo;Report a missing
                song&rdquo; link at the bottom of any song page.
            </p>
            <a href="/request" data-navigate="request" class="btn btn-primary">
                <i class="fa-solid fa-paper-plane me-1" aria-hidden="true"></i>
                Open the request form
            </a>
        </div>
    </div>

</section>
