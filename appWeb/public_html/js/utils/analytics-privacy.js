/**
 * iHymns — what analytics may see, and when it may run
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: one small rule book for every analytics service. It answers "may this page load analytics at all?"
 * and "what web address may be sent?". A web address that carries a secret (a set-list edit link, a sign-in
 * or reset link) must never reach an analytics company.
 *
 * DETAIL: this is a CLASSIC script, not a module. index.php writes it inline at the top of <head>, so it has
 * run before any analytics loader and needs no network request (it works offline too). The services read the
 * address bar themselves, so hiding a secret in our own events is not enough. The rule is therefore that a
 * page with a secret address never has an analytics script on it: the loaders skip it, and moving INTO one
 * from a page that has them is a full page load (router.js, and the popstate listener below).
 * The privacy page promises this: tests/test-analytics-privacy.js holds it to it.
 *
 * https://developer.mozilla.org/en-US/docs/Web/API/URL
 */
(function (win) {
    'use strict';

    /* The same key as STORAGE_ANALYTICS_CONSENT in js/constants.js (a classic script cannot import it;
       the test compares the two). */
    var CONSENT_KEY = 'ihymns_analytics_consent';

    /* A shared set list: the part after "shared/" is the key to the list. Encoded and doubled slashes count. */
    var SHARED = /((?:\/|%2f)+setlists?(?:\/|%2f)+shared(?:\/|%2f)+)[^?#]+/i;

    var loaded = false;

    /* The address with everything that could be private taken off: the options, the part after "#", and a
       shared list's key. Takes a path or a whole address and returns the same kind. */
    function safeAddress(address) {
        return String(address || '').split('#')[0].split('?')[0].replace(SHARED, '$1[token]');
    }

    /* True when the address itself holds something that must not be seen. Campaign tags (utm_...) are the
       one kind of option that is allowed. Anything unreadable counts as secret. */
    function isSecret(address) {
        try {
            var url = new URL(String(address || ''), 'https://ihymns.invalid/');
            if (SHARED.test(url.pathname)) { return true; }
            var secret = false;
            url.searchParams.forEach(function (value, key) {
                if (key.indexOf('utm_') !== 0) { secret = true; }
            });
            return secret || url.hash.indexOf('=') !== -1;
        } catch (e) {
            return true;
        }
    }

    /* The stored answer. If the browser will not let us read it, treat it as "no". */
    function consent() {
        try { return win.localStorage.getItem(CONSENT_KEY); } catch (e) { return 'denied'; }
    }

    /* Has the person allowed analytics? "Decline" always wins. Otherwise "Accept", or Do Not Track (which
       the privacy page describes: services still run, in their limited mode, and no banner is shown). */
    function consented(dnt) {
        var answer = consent();
        return answer !== 'denied' && (answer === 'granted' || !!dnt);
    }

    /* May a service load on the page as it is now? The page we came from counts too, because services
       send it along as "where the visitor came from". */
    function allows(dnt) {
        var from = (win.document && win.document.referrer) || '';
        return consented(dnt) && !isSecret(win.location.href) && !(from && isSecret(from));
    }

    win.iHymnsAnalyticsPrivacy = {
        safeAddress: safeAddress,
        isSecret: isSecret,
        consented: consented,
        allows: allows,
        markLoaded: function () { loaded = true; },
        /* Moving to this address must be a full page load, so that no loaded service sees it. */
        mustReload: function (address) { return loaded && isSecret(address); },
    };

    /* Back / Forward onto a secret address: stop the services' own listeners and load the page afresh.
       Capture-phase listeners on window run before the ordinary ones. */
    win.addEventListener('popstate', function (event) {
        if (loaded && isSecret(win.location.href)) {
            event.stopImmediatePropagation();
            win.location.reload();
        }
    }, true);
}(window));
