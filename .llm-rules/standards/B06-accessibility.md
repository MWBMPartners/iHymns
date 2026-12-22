# B6. Accessibility

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all apps, whether web or native.
**Checked:** by the automated checks (B11), and in the end-of-queue and pre-release standards check (A11).

**We take accessibility seriously.** Every app must be usable by everyone.

1. **Standard:** WCAG 2.2 (<https://www.w3.org/TR/WCAG22/>).
   - **Level AA** is the minimum for every app.
   - **Level AAA** is met wherever achievable.
   - **Native apps** apply WCAG 2.2 using W3C's WCAG2ICT guidance (which explains how WCAG applies outside web pages), plus the platform's own accessibility guidelines (e.g. Apple's: <https://developer.apple.com/design/human-interface-guidelines/accessibility>; more in B9).
2. **Minimum practical requirements.** These are not the whole standard:
   - **Keyboard:** everything works using the keyboard alone, with a clearly visible focus indicator.
   - **Screen readers:** everything works with screen readers (VoiceOver, NVDA, TalkBack).
   - **Contrast:** text contrast is at least 4.5:1 (3:1 for large text) for AA. Aim for 7:1 (4.5:1 for large text) for AAA.
   - **Text size:** text can be enlarged to 200% without breaking the layout. On Apple platforms, respect Dynamic Type.
   - **Images:** every meaningful image has alt text. Decorative images use `alt=""`.
   - **Forms:** every form field has a visible label. Errors are explained in words, never by colour alone.
   - **Click and tap targets:** at least 24 × 24 CSS pixels for AA. Aim for 44 × 44 for AAA.
   - **Motion:** respect the user's "reduce motion" setting (`prefers-reduced-motion`).
   - **Language:** set the page language (the `lang` attribute).
   - **Built-in elements first:** use built-in HTML elements before ARIA (extra accessibility attributes). Use ARIA only when no built-in element fits.
3. **Testing:** run an automated accessibility check and a manual keyboard and screen-reader pass. Automated tools only catch some problems, so the manual pass is required. Mark anything not tested as **NOT RUN**.
4. **Accessibility statement:** every web app includes an accessibility statement page saying which standard it meets, any known issues, and how to report a problem.
