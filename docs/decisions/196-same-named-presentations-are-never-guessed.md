# D-196 · Same-named presentations in one upload are never guessed

**Date:** 2026-12-30

**Question:** A ProPresenter playlist is a running order that comes with its song files. If two of those files have the same name (for example in two different folders), the import could put the wrong hymn in the set list without a warning. How should same-named files be handled?

**Answer:** Don't guess. The set-list slot becomes a placeholder, with a warning that names the files. No media and no existing song is attached for them. The files still import as songs where that is safe. This applies when the names match in any folder, with any capitals, or are identical inside the ZIP.

**Rules out:** Using the folder names to work out which file was meant. Refusing the whole playlist. Silently taking the first or the last file with that name.

**Where:** `_bulkImport_proplaylistMatchEntries()` and the `song-ambiguous` step in `appWeb/public_html/includes/song_importers.php`; `tests/php/test-pp7-same-named.php`.

**Supersedes:** Nothing.

**Related:** #2441, D-188.
