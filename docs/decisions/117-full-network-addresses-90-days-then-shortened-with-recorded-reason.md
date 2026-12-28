# D-117 · Full network addresses are kept 90 days, then shortened where the law treats them as personal data, with the reason recorded

**Date:** 2026-12-28

**Question:** How should network (IP) addresses be kept for analytics and support?

**Answer:** The full address is kept for 90 days. After 90 days, in countries and regions that class a network address as personal data (or the equivalent), the stored address is shortened by dropping its last part, and the exact reason (which region's rule applied and when) is recorded each time. Elsewhere the full address may stay. The owner's reason: keeping more allows wider analytics and support, and shortening can reduce long-term accuracy.

**Rules out:** Keeping full addresses with no end date everywhere; dropping every address after 90 days.

**Where:** Analytics expansion (#2398) and the activity log (#2401).

**Supersedes:** Nothing.

**Note:** this refines the "other log data is kept" part of D-116 for network addresses only. Which regions count as "personal data" is a list a Global Admin can maintain; it starts with the UK, EU/EEA and any region the plan's step 0 confirms.

**Related:** D-114, D-116.
