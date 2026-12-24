/**
 * iHymns - the sign-in window (#2300, plan phase W2, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * This draws the window people use to sign in, make an account, or get back into an account
 * they forgot the password to. It has five screens, one at a time:
 *   - Sign in              username + password, a "Forgot password?" button that is ALWAYS there,
 *                          and the other ways to sign in (drawn from one small list).
 *   - Create account       says what you get, and asks for an email address (and says why).
 *   - Forgot password      "Email me a link". The answer is always the same sentence.
 *   - Choose a new password   what the emailed link opens. Nobody ever pastes a code.
 *   - Emailed code         the older "email me a sign-in code" way in, kept as an extra choice.
 *
 * Detailed
 * --------
 *  - `showAuthWindow(auth, screen, opts)` is the one entry point; `UserAuth.showAuthModal()` calls
 *    it, so every page that opens the window keeps working.
 *  - Everything that talks to the server stays on `UserAuth` (login, register, forgotPassword,
 *    resetPasswordWithToken, requestEmailCode, verifyEmailCode, signInWithApple), so the one
 *    sign-in maker, the web-platform word (rule #55) and the CAPTCHA wiring are not copied here.
 *  - The window branches on the HTTP status plus the machine `reason` word, never on the server's
 *    sentence (rule #35). The one word it knows about for joining is `email_required`; the server
 *    holds the same word (`includes/account_signup.php`) and a guard keeps the two equal.
 *  - SIGN-IN CHOICES come from `AUTH_SIGN_IN_CHOICES`. Adding "Continue with SIGNula.id" later is
 *    ONE more entry there (plus rows in `tblUserAuthProviders` on the server). None is shown now.
 *  - The emailed link is `/login?reset_token=...`. The name of that parameter is exported as
 *    `AUTH_RESET_PARAM`; `UserAuth._consumeAuthUrlParams()` reads it and a guard derives the name
 *    the server puts in the email from api.php, so the two cannot drift (rule #33).
 *  - Nothing the person typed is ever put into the page as markup; text is set with `textContent`.
 */

/** The word the server sends when a self sign-up has no email address. Kept equal to PHP by a guard. */
export const AUTH_REASON_EMAIL_REQUIRED = 'email_required';

/** The server words for a reset that cannot go ahead. Kept equal to api.php by a guard. */
export const AUTH_REASON_RESET_LINK_INVALID = 'reset_link_invalid';
export const AUTH_REASON_PASSWORD_LENGTH = 'password_length';

/** The query-string name the emailed reset link uses (`/login?reset_token=...`). */
export const AUTH_RESET_PARAM = 'reset_token';

/** The one sentence shown after "Email me a link", whatever happened (so it tells nobody anything). */
export const AUTH_FORGOT_REPLY =
    'If that account has an email, a link is on its way. No email on your account? Ask your church admin.';

/** The screens, in the order they are built. */
export const AUTH_SCREENS = ['signin', 'create', 'forgot', 'reset', 'code'];

/**
 * The ways of signing in other than a username and password. ONE entry each.
 *   id         short name (used for data-choice and the button id)
 *   label      the button words
 *   icon       a FontAwesome class string
 *   btnClass   the Bootstrap button colour class
 *   screens    on which screens the button is offered
 *   available  (appStatus) => boolean   shown only when true; absent means always
 *   screen     opens another screen of this window (no server call of its own)
 *   run        async (auth) => { success, error?, flow? }   signs in directly
 *   welcome    (result) => text for the toast after a direct sign-in
 * A later "Continue with SIGNula.id" is one more entry here and nothing else in this file.
 */
export const AUTH_SIGN_IN_CHOICES = [
    {
        id: 'apple',
        label: 'Sign in with Apple',
        icon: 'fa-brands fa-apple',
        btnClass: 'btn-dark',
        screens: ['signin', 'create'],
        available: (status) => status?.appleWebLoginEnabled === true && !!status?.appleSiwaServicesId,
        run: (auth) => auth.signInWithApple({ link: false }),
        welcome: (result) => (result.flow === 'created'
            ? 'Account created with Apple! Already had an iHymns account? Sign in and link Apple from Settings.'
            : 'Signed in with Apple! Syncing your data...'),
    },
    {
        id: 'email-code',
        label: 'Email me a sign-in code',
        icon: 'fa-solid fa-envelope',
        btnClass: 'btn-outline-secondary',
        screens: ['signin'],
        available: (status) => status?.emailLoginEnabled !== false,
        screen: 'code',
    },
];

const TITLES = {
    signin: 'Sign in',
    create: 'Create account',
    forgot: 'Forgot password?',
    reset: 'Choose a new password',
    code: 'Sign in with an emailed code',
};

/** The markup of the window. Static text only: nothing a person typed is ever placed in it. */
function windowHtml() {
    return `
<div class="modal-dialog modal-dialog-centered">
  <div class="modal-content">
    <div class="modal-header">
      <h5 class="modal-title" id="user-auth-modal-label">
        <i class="fa-solid fa-user me-2" aria-hidden="true"></i><span id="auth-modal-title">Sign in</span>
      </h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>
    <div class="modal-body">
      <div id="auth-error" class="alert alert-danger d-none" role="alert"></div>
      <div id="auth-notice" class="alert alert-success d-none" role="status"></div>
      <div id="auth-captcha-host" class="mb-3"></div>

      <section data-screen="signin" aria-labelledby="auth-modal-title">
        <form id="auth-signin-form" novalidate>
          <div class="mb-3">
            <label for="auth-username" class="form-label">Username</label>
            <input type="text" class="form-control" id="auth-username" autocomplete="username" required>
          </div>
          <div class="mb-3">
            <label for="auth-password" class="form-label">Password</label>
            <input type="password" class="form-control" id="auth-password" autocomplete="current-password" required>
          </div>
          <div data-captcha-slot="login"></div>
          <button type="submit" class="btn btn-primary w-100" data-submit>Sign in</button>
        </form>
        <div class="text-center mt-2">
          <button type="button" class="btn btn-link btn-sm" data-go="forgot">Forgot password?</button>
        </div>
        <div data-choices="signin" class="d-grid gap-2 mt-2"></div>
        <hr>
        <div class="text-center">
          <span class="text-secondary small">No account?</span>
          <button type="button" class="btn btn-link btn-sm" data-go="create">Create one</button>
        </div>
      </section>

      <section data-screen="create" aria-labelledby="auth-modal-title" hidden>
        <p class="mb-1 fw-semibold">What you get</p>
        <ul class="small mb-3">
          <li>Your favourites and set lists on every device you sign in on</li>
          <li>Sharing set lists with other people</li>
          <li>Updates on song requests you send</li>
        </ul>
        <form id="auth-create-form" novalidate>
          <div class="mb-3">
            <label for="auth-create-display-name" class="form-label">Display name</label>
            <input type="text" class="form-control" id="auth-create-display-name" placeholder="Your name" autocomplete="name">
          </div>
          <div class="mb-3">
            <label for="auth-create-username" class="form-label">Username</label>
            <input type="text" class="form-control" id="auth-create-username" autocomplete="username" required>
          </div>
          <div class="mb-3">
            <label for="auth-create-email" class="form-label">Email address <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
            <input type="email" class="form-control" id="auth-create-email" autocomplete="email" required aria-describedby="auth-create-email-why auth-create-email-error">
            <div id="auth-create-email-why" class="form-text">We use it to email you a link if you forget your password.</div>
            <div id="auth-create-email-error" class="invalid-feedback" role="alert"></div>
          </div>
          <div class="mb-3">
            <label for="auth-create-password" class="form-label">Password</label>
            <input type="password" class="form-control" id="auth-create-password" autocomplete="new-password" minlength="8" required aria-describedby="auth-create-password-hint">
            <div id="auth-create-password-hint" class="form-text">At least 8 characters.</div>
          </div>
          <div data-captcha-slot="register"></div>
          <button type="submit" class="btn btn-primary w-100" data-submit>Create account</button>
        </form>
        <div data-choices="create" class="d-grid gap-2 mt-2"></div>
        <hr>
        <div class="text-center">
          <span class="text-secondary small">Already have an account?</span>
          <button type="button" class="btn btn-link btn-sm" data-go="signin">Sign in</button>
        </div>
      </section>

      <section data-screen="forgot" aria-labelledby="auth-modal-title" hidden>
        <p class="small text-secondary">Give your username or email address and we will email you a link to choose a new password.</p>
        <form id="auth-forgot-form" novalidate>
          <div class="mb-3">
            <label for="auth-forgot-username" class="form-label">Username or email</label>
            <input type="text" class="form-control" id="auth-forgot-username" autocomplete="username" required>
          </div>
          <div data-captcha-slot="password_reset"></div>
          <button type="submit" class="btn btn-primary w-100" data-submit>Email me a link</button>
        </form>
        <div class="text-center mt-3">
          <button type="button" class="btn btn-link btn-sm" data-go="signin">Back to sign in</button>
        </div>
      </section>

      <section data-screen="reset" aria-labelledby="auth-modal-title" hidden>
        <form id="auth-reset-form" novalidate>
          <div class="mb-3">
            <label for="auth-reset-password" class="form-label">New password</label>
            <input type="password" class="form-control" id="auth-reset-password" autocomplete="new-password" minlength="8" required aria-describedby="auth-reset-hint">
            <div id="auth-reset-hint" class="form-text">At least 8 characters.</div>
          </div>
          <button type="submit" class="btn btn-primary w-100" data-submit>Save new password</button>
        </form>
        <div class="text-center mt-3">
          <button type="button" class="btn btn-link btn-sm" data-go="signin">Back to sign in</button>
        </div>
      </section>

      <section data-screen="code" aria-labelledby="auth-modal-title" hidden>
        <form id="auth-code-request-form" novalidate>
          <div class="mb-3">
            <label for="auth-code-email" class="form-label">Email address</label>
            <input type="email" class="form-control" id="auth-code-email" autocomplete="email" required>
          </div>
          <div data-captcha-slot="email_login"></div>
          <button type="submit" class="btn btn-primary w-100" data-submit>Send me a code</button>
        </form>
        <form id="auth-code-verify-form" class="d-none" novalidate>
          <div class="mb-3">
            <label for="auth-code-input" class="form-label">The 6-digit code we emailed you</label>
            <input type="text" class="form-control text-center" id="auth-code-input" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" autocomplete="one-time-code" required>
          </div>
          <button type="submit" class="btn btn-primary w-100" data-submit>Sign in</button>
        </form>
        <div class="text-center mt-3">
          <button type="button" class="btn btn-link btn-sm" data-go="signin">Back to sign in</button>
        </div>
      </section>
    </div>
  </div>
</div>`;
}

/**
 * Open the sign-in window.
 *
 * @param {object} auth   the UserAuth instance (does every server call)
 * @param {string} [screen='signin']  one of AUTH_SCREENS (the old 'login' / 'register' words still work)
 * @param {{resetToken?: string}} [opts]  `resetToken` is what the emailed link carried; it is held in memory only
 */
export function showAuthWindow(auth, screen = 'signin', opts = {}) {
    document.getElementById('user-auth-modal')?.remove();

    const start = screen === 'login' ? 'signin' : (screen === 'register' ? 'create' : screen);
    let resetToken = String(opts.resetToken || '');
    let codeEmail = '';
    let current = AUTH_SCREENS.includes(start) ? start : 'signin';

    const modal = document.createElement('div');
    modal.id = 'user-auth-modal';
    modal.className = 'modal fade';
    modal.tabIndex = -1;
    modal.setAttribute('aria-labelledby', 'user-auth-modal-label');
    modal.setAttribute('aria-hidden', 'true');
    modal.innerHTML = windowHtml();
    document.body.appendChild(modal);
    const bsModal = new bootstrap.Modal(modal);

    const $ = (sel) => modal.querySelector(sel);
    const errorEl = $('#auth-error');
    const noticeEl = $('#auth-notice');

    const showError = (text) => { errorEl.textContent = text; errorEl.classList.remove('d-none'); };
    const showNotice = (text) => { noticeEl.textContent = text; noticeEl.classList.remove('d-none'); };
    const clearMessages = () => {
        errorEl.classList.add('d-none');
        noticeEl.classList.add('d-none');
        const emailErr = $('#auth-create-email-error');
        if (emailErr) emailErr.textContent = '';
        $('#auth-create-email')?.classList.remove('is-invalid');
    };

    /** Lock a form's button while a call is out, so a double click cannot send twice. */
    const busy = (form, on, idleText, busyText) => {
        const btn = form.querySelector('[data-submit]');
        if (!btn) return;
        btn.disabled = on;
        btn.setAttribute('aria-busy', on ? 'true' : 'false');
        btn.textContent = on ? busyText : idleText;
    };

    /** Move the one shared CAPTCHA host into the form that needs it, and mount the right widget. */
    const mountCaptchaFor = (name) => {
        const slot = modal.querySelector(`[data-screen="${current}"] [data-captcha-slot="${name}"]`);
        const host = $('#auth-captcha-host');
        if (!slot || !host) return;
        /* The host is shared by every screen, so tear down whatever widget it held before it moves
           (a screen whose form is not gated must not show another form's box). */
        const widgets = auth._captchaWidgets || {};
        Object.keys(widgets).forEach((k) => { widgets[k]?.remove(); widgets[k] = null; });
        host.textContent = '';
        slot.appendChild(host);
        if (name === 'login' || name === 'register') {
            auth._mountAuthFormCaptcha(modal, name === 'register' ? 'register' : 'login');
        } else {
            auth._mountStandaloneCaptcha(host, name);
        }
    };

    const go = (name, { keepMessages = false } = {}) => {
        current = name;
        if (!keepMessages) clearMessages();
        modal.querySelectorAll('section[data-screen]').forEach((s) => { s.hidden = s.dataset.screen !== name; });
        $('#auth-modal-title').textContent = TITLES[name];
        if (name === 'signin') mountCaptchaFor('login');
        else if (name === 'create') mountCaptchaFor('register');
        else if (name === 'forgot') mountCaptchaFor('password_reset');
        else if (name === 'code') mountCaptchaFor('email_login');
        const first = modal.querySelector(`[data-screen="${name}"] input:not([type="hidden"]):not(.d-none)`);
        setTimeout(() => first?.focus(), 60);
    };

    /* ---- the extra ways in, drawn from the one list ---- */
    const renderChoices = (status) => {
        modal.querySelectorAll('[data-choices]').forEach((box) => {
            box.textContent = '';
            const where = box.dataset.choices;
            AUTH_SIGN_IN_CHOICES
                .filter((c) => c.screens.includes(where) && (!c.available || c.available(status)))
                .forEach((c) => {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.className = `btn ${c.btnClass} w-100`;
                    b.dataset.choice = c.id;
                    const i = document.createElement('i');
                    i.className = `${c.icon} me-2`;
                    i.setAttribute('aria-hidden', 'true');
                    b.append(i, document.createTextNode(c.label));
                    box.appendChild(b);
                });
        });
    };
    auth._ensureAppStatus().then(renderChoices).catch(() => renderChoices({}));

    const finishSignIn = (toast) => {
        bsModal.hide();
        auth._updateHeaderState();
        auth.app.setList?.renderSyncBar();
        auth.app.showToast?.(toast, 'success', 4000);
        auth.triggerUserDataSync();
    };

    /* ---- clicks: moving between screens, and the extra ways in ---- */
    modal.addEventListener('click', async (e) => {
        const goBtn = e.target.closest('[data-go]');
        if (goBtn && modal.contains(goBtn)) { go(goBtn.dataset.go); return; }
        const choiceBtn = e.target.closest('[data-choice]');
        if (!choiceBtn) return;
        const choice = AUTH_SIGN_IN_CHOICES.find((c) => c.id === choiceBtn.dataset.choice);
        if (!choice) return;
        if (choice.screen) { go(choice.screen); return; }
        clearMessages();
        choiceBtn.disabled = true;
        const result = await choice.run(auth);
        choiceBtn.disabled = false;
        if (result.success) finishSignIn(choice.welcome ? choice.welcome(result) : 'Signed in!');
        else showError(result.error || `${choice.label} did not work. Please try again.`);
    });

    /* ---- Sign in ---- */
    $('#auth-signin-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const username = $('#auth-username').value.trim();
        const password = $('#auth-password').value;
        clearMessages();
        if (!username || !password) { showError('Username and password are required.'); return; }
        busy(form, true, 'Sign in', 'Signing in…');
        const result = await auth.login(username, password);
        busy(form, false, 'Sign in', 'Signing in…');
        if (result.success) finishSignIn('Signed in! Syncing setlists...');
        else showError(result.error);
    });

    /* ---- Create account ---- */
    $('#auth-create-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const username = $('#auth-create-username').value.trim();
        const password = $('#auth-create-password').value;
        const displayName = $('#auth-create-display-name').value.trim();
        const email = $('#auth-create-email').value.trim();
        clearMessages();
        const emailMissing = () => {
            $('#auth-create-email').classList.add('is-invalid');
            $('#auth-create-email-error').textContent = 'Please give an email address, so we can help if you forget your password.';
            $('#auth-create-email').focus();
        };
        if (!username || !password) { showError('Username and password are required.'); return; }
        if (!email) { emailMissing(); return; }
        busy(form, true, 'Create account', 'Creating your account…');
        const result = await auth.register(username, password, displayName || username, email);
        busy(form, false, 'Create account', 'Creating your account…');
        if (result.success) {
            finishSignIn(result.verificationEmailSent
                ? 'Account created! Check your email to verify your address. Syncing setlists...'
                : 'Account created! Syncing setlists...');
        } else if (result.status === 400 && result.reason === AUTH_REASON_EMAIL_REQUIRED) {
            emailMissing();
        } else {
            showError(result.error);
        }
    });

    /* ---- Forgot password: always the same answer ---- */
    $('#auth-forgot-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const who = $('#auth-forgot-username').value.trim();
        clearMessages();
        if (!who) { showError('Please enter your username or email.'); return; }
        busy(form, true, 'Email me a link', 'Sending…');
        const result = await auth.forgotPassword(who);
        busy(form, false, 'Email me a link', 'Sending…');
        if (result.success) showNotice(AUTH_FORGOT_REPLY);
        else if (result.status === 429) showError('Too many requests just now. Please try again in a little while.');
        else showError(result.error || 'We could not send that just now. Please try again.');
    });

    /* ---- Choose a new password (the emailed link opens this) ---- */
    $('#auth-reset-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const password = $('#auth-reset-password').value;
        clearMessages();
        if (password.length < 8) { showError('Please use at least 8 characters.'); return; }
        busy(form, true, 'Save new password', 'Saving…');
        const result = await auth.resetPasswordWithToken(resetToken, password);
        busy(form, false, 'Save new password', 'Saving…');
        if (result.success) {
            resetToken = '';
            $('#auth-reset-password').value = '';
            go('signin');
            showNotice('Your password is changed. Sign in with the new one.');
        } else if (result.status === 400 && result.reason === AUTH_REASON_RESET_LINK_INVALID) {
            showError('This link has expired or has already been used. Ask for a new one.');
            resetToken = '';
            go('forgot', { keepMessages: true });
        } else if (result.status === 400 && result.reason === AUTH_REASON_PASSWORD_LENGTH) {
            showError('Please use between 8 and 128 characters.');
        } else {
            showError(result.error || 'We could not save that just now. Please try again.');
        }
    });

    /* ---- Emailed sign-in code ---- */
    $('#auth-code-request-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const email = $('#auth-code-email').value.trim();
        clearMessages();
        if (!email) { showError('Please enter your email address.'); return; }
        busy(form, true, 'Send me a code', 'Sending…');
        const result = await auth.requestEmailCode(email);
        busy(form, false, 'Send me a code', 'Sending…');
        if (result.success) {
            codeEmail = email;
            showNotice(result.message || 'A 6-digit code has been sent to your email.');
            form.classList.add('d-none');
            $('#auth-code-verify-form').classList.remove('d-none');
            $('#auth-code-input').focus();
        } else {
            showError(result.error);
        }
    });
    $('#auth-code-verify-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const code = $('#auth-code-input').value.trim();
        clearMessages();
        if (code.length !== 6) { showError('Please enter the 6-digit code.'); return; }
        busy(form, true, 'Sign in', 'Checking…');
        const result = await auth.verifyEmailCode(codeEmail, code);
        busy(form, false, 'Sign in', 'Checking…');
        if (result.success) auth._onLoginSuccess(result.data, bsModal);
        else showError(result.error);
    });

    modal.addEventListener('hidden.bs.modal', () => modal.remove());
    go(current);
    bsModal.show();
    return modal;
}
