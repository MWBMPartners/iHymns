# C6. Polish check ("doesn't look AI-generated")

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** on the schedule in A11, or whenever asked.
**Follows:** all of Part A.

**Aim:** find the tiny details that would make someone glance at the app for five seconds and think "this is AI-generated", then fix them.

Check for, and fix:

1. **Domain and version:** the app isn't still using a default public version or a preview domain. Users should reach the real, finished app on its own domain, not a default public build, or a temporary, staging or preview address from the hosting provider.
2. **Every page has its own unique:** title, meta description, favicon, Open Graph image, canonical URL, and a proper social-media preview.
3. **The "boring" pages and states that often get skipped:** a proper 404 page, loading states, empty states, and useful error messages.
4. **Page structure:** headings in the correct order with no broken hierarchy, alt text on every image, and a proper sitemap and metadata.
5. **Leftovers:** no console errors, no leftover console logs, no exposed development files, and no oversized JavaScript bundles.
6. **Every screen size and situation:** phone, tablet and unusual screen sizes, plus very long text, empty data and error states.
7. **Consistency from page to page:** spacing, fonts, buttons, corner rounding (border radius), icons and components.
8. **Everything actually works:** test every button and link, and find anything that looks like it works but doesn't.

Skip checks that don't apply (for example, page metadata in an app with no web pages) and list which ones were skipped.

Report what was found and fixed using the end-of-run headings (A4.2). Mark anything you couldn't test as **NOT RUN**.
