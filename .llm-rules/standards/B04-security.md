# B4. Security

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all apps (web, native and services).
**Checked:** by the automated checks (B11), and in the end-of-queue and pre-release standards check (A11).

**Security is the most important standard.** Meet, and where possible beat, current security standards.

1. **OWASP ASVS 5.0** (the current application-security checklist: <https://owasp.org/www-project-application-security-verification-standard/>):
   - **Level 2** for every app;
   - **Level 3** for any app that handles sign-in, payments or sensitive personal data.
2. **OWASP Top 10:2025** (<https://owasp.org/Top10/2025/>): no app may contain any of the ten listed risks.
3. **Native apps** (iOS, macOS, Android): also meet OWASP MASVS (<https://mas.owasp.org/MASVS/>) at the level matching point 1. Apple-specific rules are in B9.
4. **Minimum rules for every web app.** These come on top of ASVS, not instead of it:
   - **HTTPS only.** Redirect HTTP to HTTPS and send the `Strict-Transport-Security` header. Use TLS 1.2 at minimum and TLS 1.3 where the host supports it. If the hosting doesn't allow this, report it under **Blocked on me**.
   - **Security headers:** `Content-Security-Policy` (avoiding `'unsafe-inline'` and `'unsafe-eval'` wherever possible, and including `frame-ancestors`), `X-Content-Type-Options: nosniff`, `Referrer-Policy` and `Permissions-Policy`. Target grade: **A+** on the MDN HTTP Observatory (<https://developer.mozilla.org/en-US/observatory>).
   - **Output escaping:** escape everything shown on a page for where it appears. For HTML, use `htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')`.
   - **Input checking:** check all input on the server (type, length, format, allowed values). Checks in the browser are only a convenience.
   - **Database queries:** see B8.
   - **Forms that change data** include a CSRF token (a secret per-session value that proves the form came from this site).
   - **Cookies** are set with `Secure`, `HttpOnly` and `SameSite` (`Lax` or `Strict`). Create a new session ID when a user signs in (`session_regenerate_id(true)`).
   - **Passwords** are hashed with `password_hash()`, using Argon2id where the server supports it, and checked with `password_verify()`. Upgrade old hashes with `password_needs_rehash()`. Never store or log a plain-text password.

     ```php
     if (defined('PASSWORD_ARGON2ID')) { // Argon2id is available on this server
         $algorithm = PASSWORD_ARGON2ID; // Use the strongest built-in algorithm
     } else { // Argon2id isn't available (common on shared hosting)
         $algorithm = PASSWORD_DEFAULT; // Fall back to PHP's current default (bcrypt)
     }
     $hash = password_hash($password, $algorithm); // Hash the password: https://www.php.net/manual/en/function.password-hash.php
     ```

   - **Secrets** (passwords, keys, tokens) are never stored in the repo. Keep them in environment variables, or in a config file outside the web root that is listed in `.gitignore`. In GitHub Actions, use encrypted secrets (B11).
   - **Errors:** never show error details to visitors on a live site (`display_errors` off). Log them instead, and handle every error deliberately.
   - **Dependencies** are kept up to date and checked for known security problems at every merge and deploy (`composer audit`, `npm audit`, `cargo audit`, or the equivalent for the project). No package with a known vulnerability may be shipped.
   - **File uploads:** check type and size on the server, rename the file, and store it outside the web root where possible.
   - **Rate limiting** on sign-in and other sensitive actions.
   - **Publish a `security.txt` file** (RFC 9116: <https://www.rfc-editor.org/rfc/rfc9116>) at `/.well-known/security.txt` with a contact address for reporting security problems.
5. **Automated security scanning** (code scanning, secret scanning, dependency alerts) runs on every push and PR (B11).
6. **AI tools' own safety rules:**
   - never expose secrets in commands, prompts, logs or reports;
   - never bypass an AI tool's built-in sandbox;
   - never register an unsafe self-hosted GitHub Actions runner (B11);
   - never invent or assume access to an AI provider, service or account. If access is missing, report it under **Blocked on me**.
7. **Security problems are never left for later.** This applies even outside the current task's scope (A2.5). Fix them now, or report them under **Blocked on me**.
