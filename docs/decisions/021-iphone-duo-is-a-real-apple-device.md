# D-021 · iPhone Duo is a real Apple device and gets full, proper support

**Date:** 2026-12-22

**Question:** (Owner statement.) "Ensure we also have full proper iPhone Duo support, properly as per Apple's SDK."

**Answer:** Treat iPhone Duo as a real Apple device with its own screen sizes (the screenshot research found Apple's listed sizes 1398x2034 outer and 2007x2853 inner, optional until April 2027) and support it fully using Apple's own SDK features for it, not just an adaptive layout. This corrects D-014, which assumed no such device existed and read "Duo" as "make layouts adapt".

**Rules out:** Treating Duo as only a wide-layout approximation; deferring it as "optional".

**Where:** New issue #2283 (research with Apple's documentation, plan, build, test on the Duo simulator, screenshots at the Duo sizes).

**Supersedes:** The "Duo" part of D-014.

**Superseded in part by:** D-022
