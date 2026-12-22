# B9. Swift and Apple platforms

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** Swift code, and apps for Apple platforms (iOS, iPadOS, macOS, watchOS, tvOS, visionOS).
**Checked:** by the automated checks (B11) and by cross-LLM review (A6).

1. **OS versions supported:**
   - **Default:** the current and previous major OS versions of each Apple platform the app supports.
   - **Per-project override:** a project may support older OS versions for longer (or set different minimums). If it does, record the decision and the minimum versions in the project's README and handoff document. That record overrides the default for that project.
   - Test on every OS version the project supports (B2).
2. **Language:** the latest stable Swift, in Swift 6 language mode (full strict concurrency checking), with no compiler warnings.
3. **Style and linting:** follow Swift's official API Design Guidelines. Lint with SwiftLint (or the project's chosen linter) with no errors, and keep formatting consistent with the project's formatter.
4. **Comments (B1):** DocC documentation comments (`///`) on every type, property and function, plus line comments.
5. **Accessibility (B6):**
   - every control has a meaningful VoiceOver label;
   - text supports Dynamic Type;
   - colours meet the contrast rules;
   - Reduce Motion and other accessibility settings are respected;
   - test with Accessibility Inspector and a manual VoiceOver pass.
6. **Security (B4):**
   - meet OWASP MASVS (B4.3);
   - store passwords, tokens and keys in the Keychain, never in `UserDefaults`, files or code;
   - keep App Transport Security on (HTTPS only), with no exceptions unless the user approves them.
7. **Privacy (B5):**
   - include an accurate privacy manifest (`PrivacyInfo.xcprivacy`) and accurate App Store privacy details;
   - ask for permissions (camera, location, contacts and so on) only when they're needed, with a clear explanation of why.
8. **Testing (B2):** Swift Testing or XCTest for logic, plus UI tests for the key user journeys.
9. **Dependencies:** use Swift Package Manager. Licences follow B14.
10. **Versions and builds:** Apple version numbers can only contain numbers (e.g. `1.4.0`), so the release stage (alpha, beta, rc) is tracked in the git tag and release notes instead (B12). The build number goes up with every upload.
11. **Never delete Xcode Archives.** They are needed to read crash reports from released apps (C9).
