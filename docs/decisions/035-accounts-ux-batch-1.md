# D-035 · Accounts, profiles and settings UX (first answers)

**Date:** 2026-12-22

**Question:** How should sign-up, password reset, sign-in protection, account deletion, the Settings page, avatars, public profiles and the saving-paused notice work?

**Answer:** Sign-in window stays, with "Create account" as its own step and a short "What you get" list. "Forgot password?" emails a link; accounts with no email ask their church admin for a link; email becomes required for new accounts, except admin-created accounts (for example app-store review accounts), which are exempt. The owner wants both passkeys and authenticator-app two-step sign-in, but they were originally planned through the owner's SIGNula.id single-sign-on project; whether to build them here or wait for that is still to be settled. Account deletion: 30-day grace period, cancelled by signing back in, reminder email 3 days before, "Delete now" still offered. Settings becomes one page in sections, each setting marked "Follows you" or "This device only". Avatars: initials by default, outside sources opt-in with a privacy note, plus photo upload (cropped, admin-removable). A simple public profile page with display name and set lists the person chooses to share. A banner on every platform while saving is paused.

**Rules out:** Required email for admin-created review accounts; separate sign-in and sign-up pages for now; immediate irreversible deletion; hidden settings tab.

**Where:** #2300.

**Supersedes:** Nothing.

**Superseded in part by:** D-036 (only the open passkeys/2FA question; the rest stands).
