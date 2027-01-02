// AppRootViewModel+Captcha.swift
// IHFeatures
//
// ELI5: The bit of the "front desk" object that finds out, once at launch,
// whether any sign-in form needs a "prove you're human" puzzle solved
// first — and, once a provider is registered, tells the login screen which
// one to draw.
//
// DETAILED: #947/#340 native scaffold
// (`.claude/captcha-native-and-outage-plan.md` §2.4). `loadAppStatus()` is
// the app's FIRST `?action=app_status` call ever (§0-7: 0 hits pre-scaffold)
// — invoked from the launch restore (`AppRootViewModel+Launch.swift`), which
// runs once per launch, so this file needs no one-shot guard of its own. Failure is swallowed to `nil` (`try?`): a dead/offline
// `app_status` call must never block launch or the sign-in flow — the app
// simply behaves exactly like a dormant install (P1 no-op, plan §3.6),
// identical to today's behaviour before this scaffold existed.
//
// `CaptchaChallengeRegistry.register(_:)` is called here too — idempotent
// (re-registering the same key just replaces the map entry), and cheap
// (`TurnstileCaptchaProvider` allocates no webview/resources until
// `makeChallengeView` is actually asked for one). Registering
// UNCONDITIONALLY, even on a dormant install, is deliberately harmless: the
// registry is consulted ONLY by `LoginView`'s `captchaSection(form:)`, which
// itself is gated on `captchaConfig` being non-nil AND the specific form
// being in `config.forms` — an unconfigured server never reaches that code
// at all, so registering a provider nobody will ever ask for costs nothing
// observable (plan's P1 dormancy proof, extended to this seam).
import IHAPI
import IHAuth
import IHModels

extension AppRootViewModel {
    /// The one reader of `?action=app_status` (#2607). Stores the answer (CAPTCHA settings and the
    /// site's switches) and applies the public-domain word, which depends on who is asking: an answer
    /// that arrives after the person changed is dropped, and a failed read changes nothing. Also
    /// registers the one shipped CAPTCHA provider (see this file's header).
    ///
    /// - Parameter quick: one attempt with a short limit, for sign-out.
    /// - Returns: what the site said, or nil if nothing usable arrived.
    @discardableResult
    func loadAppStatus(quick: Bool = false) async -> AppStatus? {
        CaptchaChallengeRegistry.register(TurnstileCaptchaProvider())
        let asker = await apiClient.currentSignIn()
        let session = syncMonitor.sessionNumber
        guard let status = await readAppStatus(quick: quick) else { return nil }
        let askerNow = await apiClient.currentSignIn()
        guard session == syncMonitor.sessionNumber, asker == askerNow else { return nil }
        appStatus = launch.knowsWhoIsSignedIn ? status : status.withoutContentScope()
        captchaConfig = status.captcha
        await sessionController.setDeviceSignInEnabled(status.deviceSignin)
        if launch.knowsWhoIsSignedIn { await applyContentScope(status.contentScope) }
        return status
    }

    private func readAppStatus(quick: Bool) async -> AppStatus? {
        let client = apiClient
        let limit = launch.quickStatusLimit
        return await withTaskGroup(of: AppStatus?.self) { group in
            group.addTask { try? await client.appStatus(singleAttempt: quick) }
            if quick {
                group.addTask {
                    try? await Task.sleep(for: limit)
                    return nil
                }
            }
            let first = await group.next() ?? nil
            group.cancelAll()
            return first
        }
    }

    /// Is `form` (a `CaptchaConfig.loginFormKey`/`.emailLoginFormKey` value)
    /// gated right now? `false` on a dormant/unconfigured install
    /// (`captchaConfig == nil`) — the pure, `nil`-safe convenience
    /// `LoginView` calls instead of unwrapping `captchaConfig` itself at
    /// every call site.
    ///
    /// ELI5: "Do I need to show the puzzle before this particular form can
    /// be submitted?"
    public func captchaRequired(for form: String) -> Bool {
        captchaConfig?.isRequired(for: form) ?? false
    }
}
