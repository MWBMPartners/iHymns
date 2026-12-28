# B13. Live data and deploy safety

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** any project with something live: a live website, server, database, app-store build, or real users' data.

1. **What counts as live:** any website, server, database, store listing or service that real users use.
2. **AI tools never do any of these without the user's explicit approval for that specific action:**
   - deploy to anything live;
   - change live data;
   - run commands or SQL on a live server or database;
   - change live server, hosting or store settings.

   Ask with a Claude Question saying what you want to do, why, the risk, and how it would be undone.
3. **Deploys:**
   - **live deploys** happen only from `main` (a tagged release, B12.6), through GitHub Actions, never by hand from a local machine;
   - **test and staging environments** may be deployed automatically from `alpha`, `beta` and `release-candidate`.
4. **Database changes:**
   - made only through numbered migration scripts kept in the repo;
   - each migration has an "up" step and a tested "down" (undo) step;
   - never edit a migration that has already been run anywhere; write a new one instead;
   - test migrations first on a copy of the database structure filled with made-up data (B5).
5. **Backups:**
   - live databases and uploaded files are backed up automatically and regularly;
   - before any deploy that changes the database, and before any risky change, take a fresh backup and confirm it can be restored;
   - test restoring a backup at least once a quarter;
   - a backup only counts once it has been verified, including an off-device copy. A local iCloud restore is not proof of an off-device cloud copy, and Time Machine showing a file as eligible for backup is not proof that the backup finished.
6. **Rollback plan.** Every live deploy has a written way to undo it (the previous release, the "down" migrations, and the backup). If something goes wrong after a live deploy, undo it first and investigate second.
7. **Destructive data actions** (for example `DROP`, `TRUNCATE`, `DELETE` without a `WHERE` clause, or bulk updates) need explicit approval on live data and on any data shared with other people.
8. **After every live deploy,** test the key user journeys, check the error logs, and report the result under **Changed**.
9. **Deploy secrets** (server passwords, keys) are kept only in GitHub's encrypted secrets (B11).
