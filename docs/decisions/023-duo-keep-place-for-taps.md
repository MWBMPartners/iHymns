# D-023 · A tapped song is kept across Duo open/close using Apple's list-selection pattern

**Date:** 2026-12-22

**Question:** The builder found a tap on a list row cannot write the saved navigation path, so only songs opened by link, intent or Spotlight were kept. Accept that, or design something else?

**Answer:** Do not accept it. Build design A from `docs/plans/duo-keep-place-taps-2283.md`: each tab records what its song side shows (a typed, saveable value), list rows use Apple's selection pattern, Home cards and Songbook tiles become buttons that set it, and the place restores after Home but is forgotten on a force-quit (Apple's normal behaviour). A short measuring test on the Duo simulator runs first; if it fails, fall back to design B and tell the owner before building it.

**Rules out:** Accepting the tap gap; saving the place to app settings so it survives a force-quit.

**Where:** #2283; plan `docs/plans/duo-keep-place-taps-2283.md`.

**Supersedes:** Nothing. Refines D-022 (OD-2).
