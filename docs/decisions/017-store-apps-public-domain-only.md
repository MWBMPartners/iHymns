# D-017 · Store apps serve only confirmed public-domain songs

**Date:** 2026-12-21

**Question:** (Owner statement, not a question.) Which songs may apps submitted to an app store show?

**Answer:** "Submitted apps to App Store (Apple or Google Play or Fire OS etc) should only service confirmed public domain songs." Every app build that goes to a store or store-run beta (TestFlight, Google Play, Amazon Appstore) shows and plays only songs whose public-domain status is confirmed. Suggested or unconfirmed status does not count. The web site is not changed by this.

**Rules out:** Songs under copyright, songs with only a *suggested* public-domain status, and store text, screenshots or review notes that show or promise any other song.

**Where:** To build, tracked in issue (see #2280): the app's store channels must send a "public-domain only" setting to the server, the server must enforce it for every app endpoint, and the apps must not cache anything else. Store text (#2276) and screenshots (#2275) must use confirmed public-domain songs only.

**Supersedes:** nothing. Interacts with the dormant content gating (rule #28), `LyricsPublicDomain`/`MusicPublicDomain` columns, and `includes/pd_suggest.php` (suggestions only).

**Superseded in part by:** D-018
