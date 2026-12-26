// CaptchaSlotView.swift
// IHFeatures
//
// ELI5: The "prove you are a person" box, shown only when the server asks for
// it on a given form. Used by the Create account and Forgot password screens.
//
// DETAILED: #2300 phase A2. Same behaviour as `LoginView.captchaSection(form:)` (shows nothing unless
// `captchaConfig` gates the form AND a provider is registered; a token is single use so the screen calls
// `reset` after every failed attempt), kept as a small shared view so the new screens do not each copy it.
import IHModels
import SwiftUI

struct CaptchaSlotView: View {
    let rootViewModel: AppRootViewModel
    let form: String
    @Binding var token: String?

    var body: some View {
        if let config = rootViewModel.captchaConfig, config.isRequired(for: form),
           let provider = CaptchaChallengeRegistry.provider(for: config.provider) {
            Section {
                provider.makeChallengeView(config: config) { solved in token = solved }
                    .frame(minHeight: 70)
            }
        }
    }

    /// Forget the solved token and tell the provider to start over. Safe to call when nothing was shown.
    static func reset(_ rootViewModel: AppRootViewModel, token: inout String?) {
        token = nil
        guard let config = rootViewModel.captchaConfig else { return }
        CaptchaChallengeRegistry.provider(for: config.provider)?.reset()
    }
}
