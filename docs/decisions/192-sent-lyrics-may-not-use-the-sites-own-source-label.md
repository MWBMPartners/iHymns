# D-192 · Sent-in lyrics may not use the site's own source label

**Date:** 2026-12-30

**Question:** A program sending lyrics names a source for them. Should it be refused the label `ihymns`, which is the source of the words visitors see?

**Answer:** Yes, refuse it, in any capitalisation, with surrounding spaces, or in any other form the database treats as the same value. Answer with a clear error and write nothing. It goes with the D-190 change, on every branch.

**Rules out:** Another program writing under the `ihymns` source; accepting the request and quietly changing the label.

**Where:** `appWeb/public_html/includes/lyrics_ingest.php` (`lyricsIngest_sourceRefusal`), called by the `lyrics_ingest` action in `appWeb/public_html/api.php`.

**Supersedes:** Nothing.

**Related:** #2461, D-190.
