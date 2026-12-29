# D-143 · Native apps also support Miracast and Matter Casting where possible

**Date:** 2026-12-29

**Question:** Which wireless "second screen" methods should the native apps support?

**Answer:** In addition to Apple AirPlay and Google Cast (Chromecast), the native apps should also support Miracast (a wireless screen-mirroring standard used mainly by Android and Windows) and Matter Casting (the casting part of the Matter smart-home standard) wherever the platform allows it. "Wherever possible" means: build each only on platforms that offer an official way to do it, and record each platform that cannot as a tracker issue rather than leaving it silent. Each method follows the same rules as the other second-screen methods (words shown on the second screen are judged by the same public-domain and licence rules).

**Rules out:** Treating AirPlay and Google Cast as the complete list; unofficial or private-API workarounds to force a method onto a platform that does not offer it.

**Where:** Not built. To be planned with the second-display work (#2393) and the Google Cast decision (D-110). Platform support (for example whether Apple devices can send to Miracast screens) is to be verified by research before building, not assumed.

**Supersedes:** Nothing.

**Related:** D-110, #2393.
