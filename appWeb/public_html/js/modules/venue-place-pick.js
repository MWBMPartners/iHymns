/**
 * iHymns — venue address picker (#2423, decision D-139)
 * ============================================================================
 * ELI5: on the Venues page, typing an address and choosing a suggestion fills in
 * the venue's own address boxes and its map pin. Nothing is saved to the shared
 * places list (only editors may change that list, so a church admin's pick used
 * to be silently lost). If a suggestion has no map position, the person is told
 * in words under the box instead of nothing happening.
 *
 * Uses the shared place-search.js in its existing `pickMode: 'value'` (no write
 * call at all — the venue form's own Save stores the values).
 *
 * @see appWeb/public_html/js/modules/place-search.js (pickMode 'value')
 * @see docs/decisions/139-*.md
 */
(function () {
    'use strict';

    /** Turn one search suggestion into the venue's own fields, or null when it has no usable map position. */
    function venueFieldsFromCandidate(c) {
        if (!c) { return null; }
        var lat = Number(c.lat), lon = Number(c.lon);
        if (c.lat === null || c.lat === undefined || c.lat === '' || c.lon === null || c.lon === undefined || c.lon === ''
            || !isFinite(lat) || !isFinite(lon) || lat < -90 || lat > 90 || lon < -180 || lon > 180) {
            return null;
        }
        var a = c.address || {};
        var street = [a.house_number, a.road].filter(Boolean).join(' ');
        var cc = a.country_code ? String(a.country_code).toUpperCase() : '';
        return {
            address:  street,
            city:     a.city || a.town || a.village || a.hamlet || '',
            postcode: a.postcode || '',
            country:  /^[A-Z]{2}$/.test(cc) ? cc : '',
            lat:      String(lat),
            lng:      String(lon)
        };
    }

    function attach(input, opts) {
        if (!input || !window.iHymnsPlaceSearch) { return; }
        var fields = opts.fields || {};
        var errorEl = opts.errorEl || null;
        function say(text) {
            if (!errorEl) { return; }
            errorEl.textContent = text;
            errorEl.hidden = !text;
        }
        window.iHymnsPlaceSearch.attach(input, {
            pickMode: 'value',
            onSelect: function (c) {
                var v = venueFieldsFromCandidate(c);
                if (!v) {
                    say('That result has no map position, so no pin was set. Choose another result or type the address and coordinates by hand.');
                    return;
                }
                say('');
                ['address', 'city', 'postcode', 'country', 'lat', 'lng'].forEach(function (k) {
                    if (fields[k]) { fields[k].value = v[k]; }
                });
            }
        });
        input.addEventListener('input', function () { say(''); });
    }

    window.iHymnsVenuePlacePick = { attach: attach, venueFieldsFromCandidate: venueFieldsFromCandidate };
})();
