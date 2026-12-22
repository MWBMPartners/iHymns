# D-006 · Disk cleanup: items A, B, C, D and H

**Date:** 2026-11-29

**Question:** The Mac's disk was full. Which rebuildable files may be removed? (A this session's leftovers, B Rust build output, C old agent build output, D other sessions' temporary files, E app downloads, F Docker, G old simulators, H local pipeline build copies.)

**Answer:** A, B, C, D and H.

**Rules out:** E, F and G, local AI models, Docker volumes, FFmpeg staging and the Apple migration staging copies. Time Machine local snapshots were not covered.

**Where:** Done 2026-11-29. Two folders in D were in use and kept; unsaved edits in another were saved first under Build Infrastructure/Logs/Maintenance.

**Supersedes:** nothing.
