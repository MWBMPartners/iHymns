# B3. Web standards

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all web-based apps and pages.
**Checked:** by the automated checks (B11), and in the end-of-queue and pre-release standards check (A11).

**Aim:** meet, and where possible beat, current web standards.

1. **HTML** follows the WHATWG HTML Living Standard and shows **zero errors** in the W3C Nu HTML Checker (<https://validator.w3.org/nu/>). Use elements for what they mean: `<button>` for actions, `<a>` for links, `<nav>`, `<main>`, `<header>`, `<footer>` and headings for page structure.
2. **CSS** follows current W3C specifications and shows **zero errors** in the W3C CSS Validation Service (<https://jigsaw.w3.org/css-validator/>). If the validator flags a valid modern feature it doesn't recognise yet, add a code comment saying so.
3. **JavaScript** follows current ECMAScript standards (modules, strict mode), uses no deprecated browser features, passes the project's linter (for example ESLint) with no errors, and produces no console errors.
4. **Browser support:** use web features listed as "Baseline: Widely available" (<https://web.dev/baseline>). If a newer feature is needed, provide a working fallback for browsers that don't support it.
5. **Performance:** meet the "good" thresholds of Google's Core Web Vitals (<https://web.dev/articles/vitals>): Largest Contentful Paint (main content shown) within 2.5 s, Interaction to Next Paint (response to clicks and taps) within 200 ms, and Cumulative Layout Shift (content jumping around) of 0.1 or less.
6. **HTTPS everywhere.** No page or resource is loaded over plain HTTP.
7. **Related standards:** security (B4), privacy and cookie consent (B5), accessibility (B6), and the polish check (C6).
