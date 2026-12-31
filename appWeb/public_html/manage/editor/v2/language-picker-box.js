/**
 * iHymns — v2 editor: language-picker-box.js (#2544, #1849)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the boxes for choosing a song's language, drawn in one place so the
 * Metadata tab and the new-song form show the same thing.
 *
 * DETAILED: the markup contract of the shared picker module
 * (js/modules/ietf-language-picker.js, #681): three inputs, each with a hidden
 * `-code` sibling, a tag preview and a hidden composed-tag output. The caller
 * runs `bootIetfLanguagePicker(box)` once the box is on the page; the module
 * reads `data-initial-tag` to fill it.
 */

/**
 * @param {string} pickerId   a fixed name from our own code, never user data
 * @param {string} inputId    id of the language input, for its <label>
 * @param {string} initialTag the BCP 47 tag to show, or ''
 * @returns {HTMLDivElement}
 */
export function languagePickerBox(pickerId, inputId, initialTag) {
    const box = document.createElement('div');
    box.className = 'ietf-picker';
    box.setAttribute('data-ietf-picker-id', pickerId);
    box.setAttribute('data-initial-tag', initialTag);
    /* Only fixed text goes into this innerHTML (the two ids are set below), so it is not an XSS surface. */
    box.innerHTML =
        '<div class="row g-1">'
      +   '<div class="col"><input type="text" class="form-control form-control-sm ietf-picker-language" autocomplete="off" placeholder="English"><input type="hidden" class="ietf-picker-language-code"></div>'
      +   '<div class="col"><input type="text" class="form-control form-control-sm ietf-picker-script" autocomplete="off" placeholder="Script (e.g. Latin)" aria-label="Script"><input type="hidden" class="ietf-picker-script-code"></div>'
      +   '<div class="col"><input type="text" class="form-control form-control-sm ietf-picker-region" autocomplete="off" placeholder="Region" aria-label="Region"><input type="hidden" class="ietf-picker-region-code"></div>'
      + '</div>'
      + '<div class="form-text small mt-1">IETF tag: <code class="ietf-tag-preview">—</code> <span class="ietf-tag-display fst-italic ms-1"></span></div>'
      + '<div class="ietf-picker-unknown-warning form-text text-warning-emphasis d-none"></div>'
      + '<input type="hidden" class="ietf-tag-output" value="">';
    box.querySelector('.ietf-picker-language').id = inputId;
    return box;
}
