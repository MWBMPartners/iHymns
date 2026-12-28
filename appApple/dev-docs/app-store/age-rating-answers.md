# Age rating answers (App Store Connect → Age Rating)

Issue #2276 · D-014 (aim 4+). Answers are based on the screens in `appApple/Packages/iHymnsKit/Sources/IHFeatures/` and the web catalogue. Apple's 2025 questionnaire (new tiers 4+, 9+, 13+, 16+, 18+) is answered from memory of its structure; **NOT VERIFIED** against the live form, so re-read each question when filling it in.

| Question (topic) | Answer | Why |
|---|---|---|
| Cartoon or fantasy violence; realistic violence; prolonged graphic violence; guns or weapons | None | Hymn and worship lyrics only. |
| Sexual content or nudity; mature or suggestive themes | None | No images beyond app icons and sheet-music PDFs. |
| Profanity or crude humour | None | Hymn texts. |
| Horror or fear themes | None | |
| Alcohol, tobacco or drug references | None | Not expected in the catalogue; **NOT VERIFIED** across all ~14,000 songs. |
| Simulated gambling; contests | None | |
| Medical or health information | None | |
| Unrestricted web access | No | Links open the system browser for specific curated pages; there is no in-app browser and no address bar. |
| User-generated content shown to other people | No | The song-request form (shown from the catalogue list when a search finds nothing) sends a request to curators; nobody else sees it. Live-session codes only show songs the leader opens. |
| Messaging or chat | No | |
| Advertising | No | |
| In-app purchases or loot boxes | No | No StoreKit. |
| Parental controls / age assurance features | None | |
| Religious content | Not an age-rating question, but the category text says Christian worship music. | |

**Expected result:** 4+.

**Risk to check:** the "Find This Elsewhere" links come from the server (Wikipedia, music services and others). The curated list can change without an app update. If it ever contained mature material the 4+ answer would be wrong. Recommendation: keep it as 4+ and review the curated link types on the website before each submission.
