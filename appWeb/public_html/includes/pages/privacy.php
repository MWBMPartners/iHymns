<?php

/**
 * iHymns — Privacy Policy Page Template
 *
 * PURPOSE:
 * Provides the privacy policy for the iHymns web/PWA application.
 * Covers data collection, storage, analytics, cookies, DNT support,
 * and user rights.
 *
 * Loaded via AJAX: api.php?page=privacy
 */

declare(strict_types=1);

$appName = $app["Application"]["Name"];
$vendorName = $app["Application"]["Vendor"]["Name"];
$legalEntity = $app["Application"]["Vendor"]["Parent"]["Name"] ?? $vendorName;
$appUrl = $app["Application"]["Website"]["URL"];

/* #2522: how long the request log is kept, read from the live setting. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'activity_log_keep.php';
try {
    $keepSetting = activityLogKeepRead(getDbMysqli());
    $keepSetting['blocked'] = activityLogKeepBlocked(getDbMysqli());
} catch (\Throwable $e) {
    error_log('[privacy] ' . $e->getMessage());
    $keepSetting = null;
}
$keepSentences = activityLogKeepPrivacyText($keepSetting);

?>

<!-- Owner/legal review: confirm company number + registered address disclosures (UK e-commerce regs) -->

<!-- ================================================================
     PRIVACY POLICY PAGE
     ================================================================ -->
<section class="page-privacy" aria-label="Privacy Policy">

    <h1 class="h4 mb-4">
        <i class="fa-solid fa-shield-halved me-2" aria-hidden="true"></i>
        Privacy Policy
    </h1>

    <p class="text-muted small mb-4">
        Last updated: 31 December 2026
    </p>

    <!-- Overview -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">1. Overview</h2>
            <p>
                <strong><?= htmlspecialchars($appName) ?></strong> is committed to protecting
                your privacy. This policy explains what information we collect, how we use it,
                and your rights when using the <?= htmlspecialchars($appName) ?> web application,
                progressive web app (PWA), and the <?= htmlspecialchars($appName) ?> API.
            </p>
            <p>
                <?= htmlspecialchars($appName) ?> is operated by
                <strong><?= htmlspecialchars($legalEntity) ?></strong>, which is the
                <strong>data controller</strong> responsible for your personal data under
                applicable data protection law.
            </p>
            <p>
                <strong>In summary:</strong> you can browse and search <strong>anonymously</strong>,
                with your preferences and history kept on your device. If you choose to
                <strong>create an account</strong> (optional — e.g. to sync favourites and set lists
                across devices), we store the limited account data described below on our servers.
                You can download all of it, or delete your account, yourself (see section 10).
                We keep server-side collection to the minimum needed to run and secure the service,
                we do not sell your data, and we respect Do Not Track (DNT) signals.
            </p>
        </div>
    </div>

    <!-- Data We Collect -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">2. Data We Collect</h2>

            <h3 class="small fw-bold mt-3">2.1 Account Data (only if you create an account)</h3>
            <p>
                Accounts are <strong>optional</strong> — you can browse, search, and use offline
                features without one. If you choose to sign in (via a magic email link, a
                password where one has been set, or Sign in with Apple), we store the following
                on our servers:
            </p>
            <ul>
                <li><strong>Email address</strong> — used to sign you in (we email you a one-time code/link) and for essential service messages. It is never sold, and not used for marketing without your consent.</li>
                <li><strong>Profile</strong> — an optional display name, your picture choice, and your preferred-languages filter.</li>
                <li>
                    <strong>Your picture</strong> — unless you choose otherwise, your picture is your initials on a
                    coloured circle, drawn on your own device: nothing about it is sent anywhere. If you choose
                    <strong>Upload a photo</strong> (in <strong>Settings &gt; Account</strong>, under
                    <strong>Picture</strong>), the photo is kept on our servers. We accept JPEG, PNG or WebP pictures of up to
                    5 MB, and we redraw the picture as a small 512 pixel square, which removes any location data or other
                    hidden information inside the file. Anyone who has the photo's address (a long random one that does not
                    contain your account number) can open it. You can delete it yourself at any time with
                    <strong>Remove my photo</strong>. An administrator can also take down a photo that should not be on the
                    site, and must write down why; that is recorded in our activity log. Your photo is erased when your
                    account is deleted. Your photo is included in the data download (as a text-encoded copy of the 512 pixel picture), and a photo an administrator has taken down is listed there as removed, without the picture.
                </li>
                <li>
                    <strong>Your public profile page</strong> — there is none unless you switch one on, in
                    <strong>Settings &gt; Account</strong>, under <strong>Public profile</strong>. When it is on,
                    anyone who has its web address can see your display name, your picture (your uploaded photo, or
                    your initials) and the set lists you ticked to show. The address contains the handle you chose, so
                    please do not use your sign-in username. Your email address and sign-in username are never shown.
                    Search engines are asked not to list the page. Turn <strong>Show my public page</strong> off and
                    it disappears at once. An administrator can hide a page that should not be on the site, and must
                    write down why; that is recorded in our activity log and shown to you. Your page and handle are
                    erased when your account is deleted, and they are included in the data download.
                </li>
                <li>
                    <strong>Reports about a public profile page</strong> — every public profile page has a
                    <strong>Report this page</strong> link, open to anyone, signed in or not. A report goes only to site
                    administrators, privately: it is not shown on the page and the person who owns the page is not told
                    about it, and it is never put in their data download. We keep what you send: the reason you chose, the
                    note if you wrote one, your email address if you chose to give one (it is never required, and is only
                    used to reply to you), the time, and which page it is about. If you were signed in, we also keep
                    your account number with the report, which administrators can see as your username. A report is
                    deleted 365 days after an administrator marks it handled; a report nobody has handled yet is kept
                    until somebody does. If your own account is deleted, the email address on any report you sent is
                    removed. To stop spam, we limit how many reports one connection and one page can receive.
                </li>
                <li><strong>Role &amp; access tier</strong> — your permission level and content-access tier; for organisation members, your organisation membership and any licence (e.g. CCLI) held by that organisation.</li>
                <li><strong>Synced content</strong> — favourites and set lists you save are synchronised to your account so they follow you across devices. Set lists may be shared via a link or collaborated on if you choose to.</li>
                <li><strong>Your choices</strong> — settings you pick while signed in follow your account to your other devices: display settings, chord style, the songbooks you opened lately, the key, capo and octave you choose for a song, and what you want written in ProPresenter&rsquo;s Album box when you export (including any words you type for it, and which church&rsquo;s default you follow).</li>
                <li>
                    <strong>Songs you open</strong> — while you are signed in we record which song you opened, when,
                    and whether it was on the website or in an app. This gives you your <strong>recently viewed</strong>
                    list on every device and the <strong>Your most viewed</strong> card on the home page, which only
                    you can see. It counts your opens on all of <?= htmlspecialchars($appName) ?>&rsquo;s sites. The public
                    &ldquo;popular&rdquo; list is made from combined totals only, counts only views on the live site,
                    and never names anyone.
                </li>
                <li>
                    <strong>Recent searches (only if you ask)</strong> — switched <strong>off</strong> unless you turn on
                    &ldquo;Keep my recent searches in my account&rdquo; in Settings. If you do, your last 20 searches are
                    kept in your account so they follow you across devices; turning it off deletes that copy from our
                    servers. Otherwise your recent searches stay on your device only.
                </li>
                <li>
                    <strong>Sign in with Apple</strong> (if you use it) — a stable, app-specific
                    Apple identifier for your account; the email Apple gives us, which may be
                    your real address or a private, forwarding &ldquo;Hide My Email&rdquo; alias
                    (ending <code>@privaterelay.appleid.com</code>); and the name Apple shares on
                    your <em>first</em> sign-in only (Apple does not send it again after that). We
                    also store a refresh token for your Apple sign-in, used solely to revoke the
                    Apple grant on Apple's side if you later delete your account or unlink Apple —
                    it is never used for anything else.
                </li>
            </ul>
            <p>
                <strong>One account on all our sites.</strong> <?= htmlspecialchars($appName) ?>&rsquo;s live site and its
                test sites (dev and beta) share one account database. The same account works on all of them, and
                anything you save while signed in on one is kept in that one account. (If saving to accounts has been
                paused on a site for maintenance, what you save there stays on your device until it is switched back
                on, and the site will say so before you sign out.)
            </p>
            <p>
                <strong>Searches are not linked to you.</strong> When you search, the words you typed or spoke to Siri are counted
                for site statistics (for example, to see what people look for) but are recorded
                <em>without</em> your name or account, even when you are signed in.
            </p>
            <p>You can download or delete your account data yourself — see <em>Your Rights</em> below.</p>

            <h3 class="small fw-bold mt-3">2.2 Data Stored Locally on Your Device</h3>
            <p>Whether or not you have an account, the following is kept in your browser. It is not sent to our servers unless you are signed in and syncing:</p>
            <ul>
                <li><strong>Recently viewed songs</strong> and <strong>recent searches</strong> (for quick access + search suggestions)</li>
                <li><strong>Display settings</strong> — theme, font size, motion/transparency, and other display options</li>
                <li><strong>Recent songbooks</strong> (also kept in your account if you are signed in), your analytics-consent choice, the PWA-install-banner and disclaimer-acceptance flags</li>
                <li>For <strong>signed-out</strong> users, your <strong>favourites and set lists</strong> are stored only on your device</li>
            </ul>
            <p>You can clear this at any time via the Settings page or by clearing your browser data.</p>
            <p>
                <strong>When you sign out.</strong> Once saving to your account is switched on for the site you are
                using, signing out on purpose also clears your personal data from <em>that browser</em>: your
                favourites, set lists, tags, history, recent songbooks, your ProPresenter Album choice and, if you keep them in your account, your recent
                searches. They stay safe in your account and come back when you sign in again. (Until saving to your
                account is switched on for that site, signing out leaves your lists in the browser, as it always did.)
                So that nothing is lost, we first send anything that has not reached your account yet; if something is
                still left (for example you have no signal), we tell you and you can try again, sign out anyway, or stay
                signed in. Your display settings stay on the browser. If your session ends by itself (for example it
                expires) your data is set aside in the browser instead, and given back when you sign in again; if
                someone else signs in first, it is kept away from them (one person&rsquo;s set-aside copy is kept at a
                time). If you then sign out on purpose, that set-aside copy is deleted as well.
            </p>
            <p>
                <strong>The iHymns apps for Apple devices.</strong> Signing out of an account always asks first if
                anything has not reached your account yet. If the sign-in ended by itself and a different person then
                signs in on the same device, the first person&rsquo;s unsent changes are kept out of sight on the
                device for 30 days, are never shown to or sent for anyone else, come back if that person signs in again,
                and are deleted after 30 days. Items you chose to keep only on the device are never sent anywhere.
                Your display settings stay on the device when you sign out. Where your settings are kept in your account,
                they are replaced by the next person&rsquo;s own settings when someone else signs in.
            </p>
            <p>
                <strong>Helping you back in.</strong> If your account has no email address, you can say that a church
                you belong to may help you back in if you forget your password. You are asked once for each church, and you
                can change your answer at any time in Settings, in Security and devices, under Who can help me back in. Nobody can make you
                a sign-in link unless you said yes (a site administrator can also do it for an account with no email
                address). The administrator has to prove who they are
                again first, and the link works once, for one hour. When a link is made, and when it is used, you get
                a notice in the app. Anyone who has the link could sign in as you, so a link you did not ask for can be
                cancelled in the same place. The fact that a link was made, and by whom, is kept in the activity log for
                the site administrators, for as long as that log&rsquo;s lines are kept; the link itself is never kept anywhere readable. After a link is used your
                other devices are signed out.
            </p>
            <p>
                <strong>Signed-in devices.</strong> Once this is switched on for the site, each device you sign in on
                (each Apple device included) gets its own sign-in, so signing out of one does not sign out the others.
                In Settings, under Signed-in devices, you can see your devices, sign any one of them out, or choose
                Sign out everywhere to end every sign-in at once, this browser included. A device&rsquo;s sign-in ends
                by itself after 30 days without being used. If you use the Apple app, it can keep an automatic sign-in
                key in your iCloud Keychain, so a new Apple device of yours can get a sign-in of its own without you
                typing your password again. That key cannot be used to sign in anywhere else: all it can do is give one
                of your own devices a sign-in of its own. It lasts 180 days from the last time it was used, and you
                can end it with Turn off in the same place. Signing out any one of your devices, signing out
                everywhere, changing or resetting your password, or switching your account off also ends it. (The
                devices you did not sign out stay signed in, and a device that is still signed in can make a fresh key
                for itself.) Whoever holds a live key could get a sign-in for your account, which is why ending it is
                so easy. A device that was signed out, or whose sign-in
                ended after 30 days unused, does not sign itself back in: you sign in again on it yourself.
                (Until this is switched on for the site, your Apple devices share one sign-in, as they always did.)
            </p>
            <p>
                <strong>Unsent changes in the Apple app.</strong> If your sign-in ends while some changes to your
                favourites or set lists have not reached your account, the Apple app keeps those changes on that
                device, out of sight and for your account only, for 30 days, and then deletes them. They come back if
                you sign in again within that time.
            </p>

            <p>
                <strong>Testers and team members.</strong> If we allow your account to take screenshots of copyrighted
                songs in our apps, we keep which group gives you this, who added you, when, and any end date. When we
                allow one account directly instead of through a group, we keep the end date, the site it applies to,
                who allowed it, when, and a short reason that only administrators can see. It ends when you leave the
                group or the end date passes. If an administrator ends it early we delete that record. If it simply runs out,
                we keep the record, including the private reason, until your account is erased. Our apps are told only until
                when you are allowed, never which group or why.
            </p>

            <h3 class="small fw-bold mt-3">2.3 Server Logs &amp; Security Data</h3>
            <p>To keep the service secure and available, our servers process a limited amount of technical data:</p>
            <ul>
                <li><strong>IP address</strong> — used for abuse-prevention and <strong>rate-limiting</strong> of heavy or automated requests. It is not used to build a profile of you. Our request log (the next two points) also records the network address of each request, so it is kept for security and fault-finding and not only for a moment.</li>
                <li><strong>Request metadata</strong> — timestamps and the requested URL, in ordinary web-server logs and in our own request log. In our own request log, the options in a web address are kept only when they are fixed ones such as a page, a songbook or a song number: <strong>words you type into search, and other free text in a web address, are not stored there</strong>, and the page you came from is reduced to its site and page, with nothing after a question mark. The secret part of a set-list <strong>edit link</strong> (the long one that lets someone change the list) is not stored either; the short id of a <strong>view link</strong> is kept on the lines that record a list being shared or the share being withdrawn, for as long as those lines are kept. Each line also records the <strong>country worked out from the network address</strong> (a two-letter code). The log does keep <strong>your browser&rsquo;s description for every visit</strong>, signed in or not, and when you are signed in it also holds your account number. Some other log lines hold words you typed in a form, for example: the name or email you typed in a failed sign-in, in a password-reset request or in an email sign-in request; a username you tried to change to; the name or email typed to add a member to a church; the name of a set list you share; and the title of a song you ask us to add.</li>
                <li><strong>What gets a line in that log</strong> — every page and every request our apps make, including the pictures our own code serves (profile pictures, church logos and QR codes), with whether it worked. Other plain files, such as the site&rsquo;s own images, scripts and styles, are not in this log. When our site calls another service (for example to send an email or a notification), a line records which kind of service it was, whether it worked and how long it took, with the same request details as above; that line does <strong>not hold who the message was for or what it said</strong>. Sending an email also writes a second line: which kind of email it was, whether it was sent, which email service, the kind of error and the number it answered with if it failed, the email service&rsquo;s reference number for it, and a short <strong>scrambled fingerprint of the address it went to</strong>. The address itself and the words of the email are not written there, but someone who already knows an address could check whether a fingerprint matches it.</li>
                <li><strong>Automatic repeat checks</strong> — during a church service your device asks every few seconds whether anything has changed, and checks for notifications from time to time. Successful checks of this kind are kept as <strong>one line with a count for each 10 minutes</strong>; a check that fails has its own line. (A site that has not yet had its database updated for this writes a line for each check.)</li>
                <li><strong>If our database cannot be reached</strong>, log lines wait in a private file on our server, which web visitors cannot open, and are moved into the log when the database is back.</li>
                <li><strong>Clean-up of that log</strong> — we have set the rule that, after 90 days, details linked to an account are removed from the log. That means the account number, your browser&rsquo;s description on those lines, and any name, email or typed text kept on a line that is about a person (including a failed sign-in, where we cannot tell whose account it was). The secret part of an edit link is also removed from older lines of any age. A full network address is also shortened (its last part dropped) for visitors in the UK and the EU/EEA, or whose country we cannot work out, with the reason for each change recorded. The browser&rsquo;s description on lines that are not linked to an account, and typed titles or set-list names on lines that hold no name or email, are not covered by this clean-up. The line about a sent email also keeps what it holds: the scrambled fingerprint of an email address is also not removed. The tool that does this is built but has <strong>not been switched on yet</strong>; until it runs on a site, it changes nothing there: the details on an older line stay as written until the line itself is removed or, on a line kept as the only copy of information, until its personal details are removed. How long the lines themselves are kept is in the section on keeping data.</li>
                <li><strong>Administrative audit log</strong> — for signed-in administrators, significant actions (logins, content edits, restores, media uploads) are recorded for accountability.</li>
            </ul>

            <h3 class="small fw-bold mt-3">2.4 Analytics Consent</h3>
            <p>
                Unless your browser sends Do Not Track, <strong>no analytics service is loaded until you accept</strong>.
                With Do Not Track you are not asked: the services this site has set up, except Microsoft Clarity, load
                in the limited way described in section 3, unless you have declined. Otherwise, when you first visit
                <?= htmlspecialchars($appName) ?>, you may be shown a consent banner asking whether
                you wish to allow analytics. You can:
            </p>
            <ul>
                <li><strong>Accept:</strong> the analytics services this site has set up are switched on in this browser</li>
                <li><strong>Decline:</strong> no analytics service is loaded and no analytics events are sent, Plausible and every other service included</li>
            </ul>
            <p>
                You can change your analytics preference at any time from the <strong>Settings &gt; Privacy</strong>
                section. Your consent choice is stored locally in your browser and is never sent to our servers.
            </p>

            <h3 class="small fw-bold mt-3">2.5 Data Collected via Analytics</h3>
            <p>When an analytics service is loaded (after you accept, or under Do Not Track), we may collect:</p>
            <ul>
                <li>Pages visited and what you do on them, for example opening a song or running a search</li>
                <li>Your network address, which the service receives with every request</li>
                <li>Browser type and version</li>
                <li>Device type (mobile, desktop, tablet)</li>
                <li>Operating system</li>
                <li>Referring website</li>
                <li>Country/region (worked out from the IP address). Our own analytics events do not include it; our request log, described in 2.3, is separate and does keep a two-letter country code on each line</li>
            </ul>
            <p>
                Our analytics events do <strong>not</strong> include your name, email, account contents, anything about
                your favourites, or the words you search for. A service can still tell which pages you opened,
                including song pages. A page whose address holds a secret (a shared set list, or a sign-in or
                password link) loads no analytics service. This information is <strong>not anonymous</strong>: it
                comes with your network address and browser details, and a service may set its own cookies to
                recognise your browser again. It is separate from the account data in 2.1.
            </p>

            <h3 class="small fw-bold mt-3">2.6 API Access (Developers)</h3>
            <p>
                <?= htmlspecialchars($appName) ?> offers an API that approved developers may use with an
                <strong>API key</strong> (issued or approved by an administrator). If you hold a key:
            </p>
            <ul>
                <li>The key is stored only as a <strong>hash</strong> with a short non-secret prefix, a label, and the scopes it is granted — never in plain text.</li>
                <li>We log per-key <strong>usage counts</strong> and the <strong>last-used time and IP</strong> for security, abuse-prevention, and rate-limiting.</li>
                <li>A key grants access only to the data its scopes allow — by default, the <strong>public catalogue</strong>. Copyrighted or otherwise gated content is never available through the public scopes; any access to gated content requires a separate, explicitly-granted scope under an appropriate licence.</li>
            </ul>

            <h3 class="small fw-bold mt-3">2.7 Church services and Go Live</h3>
            <p>
                When a congregation uses a <strong>church service</strong> to follow along live, a
                participant's device is identified only by an <strong>opaque presence token</strong>
                (plus a device-generated id) so the song display can stay in sync. This involves
                <strong>no personal information</strong> and no location tracking — presence is proven by
                the venue's rotating code, not by your location. The token expires automatically when the
                service ends or you leave.
            </p>
        </div>
    </div>

    <!-- Do Not Track -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">3. Do Not Track (DNT)</h2>
            <p>
                <?= htmlspecialchars($appName) ?> <strong>respects the Do Not Track</strong>
                (DNT) signal sent by your browser.
            </p>
            <p>When DNT is enabled:</p>
            <ul>
                <li>Unless you have declined analytics, analytics services still run for aggregate statistics (e.g., total page views). Like any web server, a service that loads receives your network address; Google Analytics is asked to anonymise it</li>
                <li>No cookies are set for tracking purposes</li>
                <li>Our request log (section 2.3) still records your network address, your browser&rsquo;s description, the page and the country, and your account number when you are signed in. The Do Not Track signal does not change that</li>
            </ul>
            <p>So Do Not Track does not make your visit anonymous to us: what the request log keeps can identify you.</p>
            <p>
                You can enable DNT in your browser's privacy settings. Most modern browsers
                support this feature.
            </p>
        </div>
    </div>

    <!-- Cookies & Cross-Domain Sync -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">4. Cookies &amp; Synchronisation Between Our Sites</h2>
            <p>
                <?= htmlspecialchars($appName) ?> uses first-party cookies sparingly:
            </p>
            <ul>
                <li><strong>Sign-in cookie</strong> (<code>ihymns_auth</code>) — set <strong>only when you sign in</strong>. It keeps you signed in across <?= htmlspecialchars($appName) ?> subdomains (on <code>.ihymns.app</code>); it is <code>HttpOnly</code>, <code>Secure</code>, and <code>SameSite=Lax</code>, has a sliding 30-day expiry, and holds only an opaque session token — no personal data.</li>
                <li><strong>Display preferences</strong> (<code>ihymns_prefs</code>) — lets the display choices you make follow you between <?= htmlspecialchars($appName) ?>&rsquo;s own sites. It is set <strong>only after you change one of those choices</strong> (or reset them), is shared by all of <?= htmlspecialchars($appName) ?>&rsquo;s sites on <code>.ihymns.app</code> <strong>including its test sites</strong> (dev and beta), and lasts up to a year, renewed each time you visit. It holds only the choices themselves: your theme, text size, motion and transparency settings, colour-blindness filter, link emphasis, page transition, default songbook, auto-update and live-search choices, keyboard shortcuts, lyric display settings and the live-session idle time. It never holds your favourites, set lists, history, sign-in details or consent choices. It is only used on a site where it has been switched on; elsewhere the older cookie below is used.</li>
                <li><strong>Older preferences cookie</strong> (<code>ihymns_sync</code>) — the earlier version of the same idea, still used on any site where the newer cookie is not yet switched on. It holds only a few of the same display settings, and no personal or tracking data.</li>
            </ul>
            <p>
                You can clear these at any time: choose <strong>Reset all settings</strong> on the Settings
                page (which also tells the other sites to forget your choices), or delete the cookies in your
                browser. If you are signed in, your display settings are also kept on your account so they
                follow you to other devices; signing out does not remove them from your account or from the browser.
            </p>
            <p>
                Third-party analytics services (if enabled and consented to) may set their own
                cookies in accordance with their respective privacy policies. When DNT is active,
                third-party tracking cookies are suppressed where possible.
            </p>
        </div>
    </div>

    <!-- Service Worker & Offline Data -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">5. Service Worker &amp; Offline Data</h2>
            <p>
                As a Progressive Web App, <?= htmlspecialchars($appName) ?> uses a service
                worker to cache application assets for offline use. This cached data:
            </p>
            <ul>
                <li>Includes application code, styles, and song data</li>
                <li>May include individual songs or entire songbooks if you choose to download them for offline use</li>
                <li>Does not include any personal information</li>
                <li>Is stored locally in your browser's cache storage</li>
                <li>Can be cleared at any time via Settings or your browser settings</li>
            </ul>
            <p>
                <strong>Downloads and closing the page.</strong> A songbook you chose to save for offline use downloads while
                iHymns is open. If you close it part-way, the download carries on from where it stopped the next time you open
                iHymns; your browser does not carry on by itself in the background. Settings, under <em>Offline and this device</em>,
                has two optional switches.
                Both are off until you turn them on:
            </p>
            <ul>
                <li><strong>Tell me when a download finishes:</strong> your browser asks for permission when you turn this on.
                    The notice is made on your own device and nothing about it is sent to us.</li>
                <li><strong>Let iHymns update the download card on my phone&rsquo;s Lock Screen:</strong> this is for the iHymns
                    app on iPhone and iPad. If you turn it on, the app will tell our server which songbook is downloading, how
                    many songs are saved and the address Apple gives for that card, never song titles. Until the apps do this,
                    turning it on only saves your choice, and no download details are sent to us for it.</li>
            </ul>
            <p>
                Both choices are saved with your other account settings when you are signed in and account settings are switched on,
                so a second device of yours respects them.
            </p>
        </div>
    </div>

    <!-- Sharing Features -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">6. Sharing Features</h2>
            <p>
                <?= htmlspecialchars($appName) ?> provides several sharing features. When you use them,
                you control what is shared:
            </p>
            <ul>
                <li><strong>Share Song:</strong> Uses your device's native share sheet (Web Share API)
                    or copies song details to clipboard. Only the song title, songbook name, and a link are shared — no personal data.</li>
                <li><strong>Shareable Set Lists:</strong> When you share a set list, the song IDs and
                    set list name are encoded into the URL. Anyone with the link can view the set list.
                    No personal data is included in the shared link.</li>
                <li><strong>Copy Song Details:</strong> Copies song metadata (title, writer, composer) to
                    your clipboard. This data does not leave your device unless you paste it elsewhere.</li>
            </ul>
        </div>
    </div>

    <!-- Security Measures -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">7. Security Measures</h2>
            <p>
                <?= htmlspecialchars($appName) ?> implements several technical measures to protect
                your browsing experience:
            </p>
            <ul>
                <li><strong>Content Security Policy (CSP):</strong> Restricts which scripts, styles, and connections are allowed, preventing cross-site scripting attacks</li>
                <li><strong>Subresource Integrity (SRI):</strong> Verifies that third-party libraries loaded from CDNs have not been tampered with</li>
                <li><strong>HTTPS:</strong> All data in transit is encrypted via TLS</li>
                <li><strong>Database security:</strong> Account data is stored in a database accessed exclusively through parameterised (prepared) statements; passwords (where set) are hashed, and session / API tokens are stored only as hashes — never in plain text.</li>
                <li><strong>Access control &amp; CSRF protection:</strong> Account and administrative actions are gated by role-based permissions and same-origin CSRF checks; database error details are never exposed to clients.</li>
            </ul>
        </div>
    </div>

    <!-- Third-Party Services -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">8. Third-Party Services</h2>
            <p>
                <?= htmlspecialchars($appName) ?> may use the following third-party services,
                each governed by their own privacy policies. The analytics services among them are loaded only when
                section 2.4 says:
            </p>
            <ul>
                <li><strong>Address search</strong> (OpenStreetMap-based services) &mdash; when a church administrator or an iHymns editor types an address to find a place, what they typed is sent to OpenStreetMap-based search services (Photon and Nominatim) so they can suggest matches. It is sent <strong>without the person&rsquo;s name or email address</strong>.</li>
                                <li><strong>CDN providers</strong> (jsDelivr, cdnjs) — for loading libraries including Bootstrap, Font Awesome, Bootstrap Icons, Tone.js, and PDF.js. These providers may log access in their server logs.</li>
                <li>
                    <strong>Apple — Sign in with Apple</strong> (if you use it) — authentication only.
                    Signing in with Apple on the web loads Apple's own JavaScript SDK from
                    <code>appleid.cdn-apple.com</code>; Apple issues the sign-in credential directly
                    to your browser, which we then verify. See Apple's own privacy policy for how
                    Apple itself handles this. <a href="https://www.apple.com/legal/privacy/" target="_blank" rel="noopener noreferrer">Privacy policy</a>
                </li>
                <li><strong>Google Analytics 4</strong> (if enabled) — usage statistics. It receives your network address and browser details and sets its own cookies (it is asked not to store any under Do Not Track). <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Privacy policy</a></li>
                <li><strong>Microsoft Clarity</strong> (if enabled and consented) — records how pages are used (clicks, scrolling and pointer movement) and draws heatmaps. Words on screen are set to be hidden in the recording. It is not switched on under Do Not Track. <a href="https://privacy.microsoft.com/privacystatement" target="_blank" rel="noopener noreferrer">Privacy policy</a></li>
                <li><strong>Plausible Analytics</strong> (if enabled) — privacy-focused, cookieless analytics. <a href="https://plausible.io/data-policy" target="_blank" rel="noopener noreferrer">Data policy</a></li>
                <li><strong>Matomo</strong> (if enabled) — self-hosted analytics, which may set its own cookies (none under Do Not Track)</li>
                <li><strong>Fathom Analytics</strong> (if enabled) — privacy-focused analytics. <a href="https://usefathom.com/legal/privacy" target="_blank" rel="noopener noreferrer">Privacy policy</a></li>
                <li>
                    <strong>Picture services</strong> (only if you choose one, signed-in users only) —
                    <strong>Gravatar</strong>, <strong>Libravatar</strong> and <strong>DiceBear</strong> are each sent
                    a scrambled form of your email address (a SHA-256 hash; the email address itself is never sent) so that
                    they can send back a picture. Gravatar and Libravatar return the picture you registered with them, or a
                    generated pattern; DiceBear draws a geometric pattern from the hash and has no picture of you. Nothing is
                    sent to any of them unless you pick that service, and if you never made a choice you get your initials.
                    You can change it any time in <strong>Settings &gt; Account</strong>, under <strong>Picture</strong>.
                    <a href="https://gravatar.com/support/data-and-privacy/" target="_blank" rel="noopener noreferrer">Gravatar privacy</a> ·
                    <a href="https://www.libravatar.org/privacy/" target="_blank" rel="noopener noreferrer">Libravatar privacy</a> ·
                    <a href="https://www.dicebear.com/legal/privacy-policy/" target="_blank" rel="noopener noreferrer">DiceBear privacy</a>
                </li>
            </ul>
        </div>
    </div>

    <!-- Data Retention -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">9. Data Retention</h2>
            <p>
                We retain <strong>account data</strong> (Section 2.1) only for as long as your
                account is active. If you delete your account, your account record and synced
                content are removed from our live database; some entries may persist briefly in
                backups before those are rotated. So that a restored backup cannot bring a deleted
                account back, we note its account number and the time it was made (nothing else), and
                delete it again after any restore. The record of which songs you opened is
                kept only with your account number removed, and anything you
                shared earlier (such as a set-list link) stays visible to the people who have it but
                can no longer be changed.
            </p>
            <p>
                <strong>Request log</strong> (Section 2.3), including IP addresses and the
                administrative audit-log entries in it: <?= htmlspecialchars($keepSentences, ENT_QUOTES, 'UTF-8') ?>
                Licence-usage records are kept separately and are not part of this. The clean-up
                of account details and network addresses described in that section has not been
                switched on yet.
            </p>
            <p>
                <strong>Analytics data</strong> (if collected) is retained by the respective
                analytics provider in accordance with their retention policies. We do not promise
                that it cannot be linked to you.
            </p>
        </div>
    </div>

    <!-- Your Rights -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">10. Your Rights</h2>
            <p>You have the right to:</p>
            <ul>
                <li><strong>Control analytics:</strong> Accept or decline analytics via the consent banner, or change your preference in Settings &gt; Privacy at any time</li>
                <li><strong>Clear your data:</strong> All locally stored data can be cleared via Settings &gt; Data &amp; Storage</li>
                <li><strong>Enable DNT:</strong> Activate Do Not Track in your browser to limit analytics as described in section 3. To stop it altogether, decline in Settings &gt; Privacy</li>
                <li><strong>Block analytics:</strong> Use browser extensions (e.g., uBlock Origin) to block analytics entirely</li>
                <li><strong>Access &amp; export your data:</strong> Export your locally stored data via Settings. If you have an account, go to <strong>Settings &gt; Your data</strong> and choose <strong>Download everything we hold about you</strong>: one file with your account details, favourites, set lists, settings and history. It never includes passwords, sign-in codes or keys. You can ask for it a few times an hour.</li>
                <li><strong>Delete your account:</strong> Permanently delete your account yourself, on the
                    website (<strong>Settings &gt; Your data</strong>, then <strong>Delete my account</strong>) or in the
                    iHymns app for iPhone, iPad, or Apple TV (Account &gt; Danger Zone). Either way you confirm it is
                    you first, with your password or an emailed code, and on the website you also type the word
                    DELETE. On the website you choose when: <strong>Delete in 30 days</strong> (where this is offered) or
                    <strong>Delete now</strong>. With <strong>Delete in 30 days</strong> you are signed out everywhere straight
                    away and your account is kept for 30 days. Signing in again before the date cancels the deletion. If we have
                    an email address for you we send a reminder 3 days before; if we do not, we cannot remind you, so write the
                    date down. The deletion happens on or shortly after the date. <strong>Delete now</strong> is not available for
                    7 days after your password was reset or your email address was changed, or after you were helped back into your account; the
                    30 day choice stays open. Deleting removes your account
                    record and synced data from our live database and revokes any linked Sign in with Apple grant.
                    If you cannot sign in, use the contact link below</li>
                <li><strong>Uninstall:</strong> Remove the PWA from your device at any time</li>
            </ul>
        </div>
    </div>

    <!-- Changes -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">11. Changes to This Policy</h2>
            <p>
                We may update this Privacy Policy from time to time. Continued use of
                <?= htmlspecialchars($appName) ?> after changes are posted constitutes
                acceptance of the revised policy.
            </p>
        </div>
    </div>

    <!-- Contact -->
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">12. Contact</h2>
            <p>
                If you have questions about this Privacy Policy, please visit
                <a href="<?= htmlspecialchars($app["Application"]["Repo"]["Issues"]["URL"]) ?>"
                   target="_blank" rel="noopener noreferrer">
                    our GitHub repository
                </a>.
            </p>
        </div>
    </div>

</section>
