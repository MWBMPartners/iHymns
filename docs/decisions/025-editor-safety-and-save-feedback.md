# D-025 · Ten editor-safety and save-feedback improvements approved together with D-024

**Date:** 2026-12-22

**Question:** Which of the ten suggested improvements to build alongside the auto-save change?

**Answer:** All ten. (1) Tunes, publishers and works are created only on Save or an explicit "Create new". (2) Checkbox and dropdown changes in the new song editor wait for Save. (3) A new song stays a local draft until the first Save. (4) Every add/edit form warns before leaving with unsaved changes. (5) Ctrl/Cmd+S saves. (6) A save-status label shows Unsaved / Saving / Saved. (7) One shared delete-confirmation dialog. (8) Save buttons lock while saving. (9) Undo for 10 seconds after deleting a musician, tune, publisher, link or credit. (10) The raw browser alert() popups become toasts.

**Rules out:** Doing only the auto-save switch; per-page copies of any of these (each is one shared module).

**Where:** #2287, #2288, #2289 under epic #2286; extends D-024.

**Supersedes:** Nothing.
