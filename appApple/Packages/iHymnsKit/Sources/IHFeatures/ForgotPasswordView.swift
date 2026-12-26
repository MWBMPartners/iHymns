// ForgotPasswordView.swift
// IHFeatures
//
// ELI5: The "Forgot password" screen. You give your username or email and we
// ask the server to email you a link. The answer on screen is always the same
// words, whether or not there is such an account, so it tells nobody anything.
//
// DETAILED: #2300 phase A2 (mirrors web W2). iPhone, iPad, Mac and Vision only.
//  - The emailed link is `https://ihymns.app/login?reset_token=...`. It opens the website's new-password
//    page in the person's normal browser (D-036: never inside the app). The app has no associated domain
//    for it, so it makes no attempt to catch it; adding one would change the Xcode project and needs the
//    owner's approval (plan Part 4, A2). The screen explains this in plain words.
//  - Success shows `AccountFormMessages.forgotPasswordAnswer`, never the server's message. Failures are
//    read by status plus reason word (rule #35).
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHModels
import SwiftUI

struct ForgotPasswordView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var who: String
    @State private var isSubmitting = false
    @State private var errorMessage: String?
    @State private var sent = false
    @State private var captchaToken: String?

    init(rootViewModel: AppRootViewModel, prefill: String = "") {
        self.rootViewModel = rootViewModel
        _who = State(initialValue: prefill)
    }

    private var canSubmit: Bool { !who.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    Text("Give your username or email address and we will email you a link to choose a new password.")
                    TextField("Username or email", text: $who)
                        #if os(iOS) || os(visionOS)
                        .textInputAutocapitalization(.never)
                        .textContentType(.username)
                        #endif
                        .autocorrectionDisabled()
                        .accessibilityHint("The username or the email address on your account.")
                        .onSubmit { Task { await submit() } }
                } footer: {
                    Text(AccountFormMessages.forgotPasswordExplanation)
                }

                CaptchaSlotView(rootViewModel: rootViewModel, form: CaptchaConfig.passwordResetFormKey, token: $captchaToken)

                if sent {
                    Section {
                        Text(AccountFormMessages.forgotPasswordAnswer)
                            .accessibilityLabel(AccountFormMessages.forgotPasswordAnswer)
                    }
                }

                if let errorMessage {
                    Section {
                        Text(errorMessage)
                            .foregroundStyle(.red)
                            .ihProblemLabel(errorMessage)
                    }
                }

                Section {
                    Button {
                        Task { await submit() }
                    } label: {
                        HStack {
                            Spacer()
                            if isSubmitting { ProgressView() } else { Text("Email Me a Link") }
                            Spacer()
                        }
                        .ihBusyName("Email Me a Link", isBusy: isSubmitting)
                    }
                    .disabled(!canSubmit || isSubmitting)
                    .accessibilityHint(canSubmit ? "" : "Enter your username or email address first.")
                }
            }
            .ihAnnounce(errorMessage ?? (sent ? AccountFormMessages.forgotPasswordAnswer : nil))
            .navigationTitle("Forgot Password")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button(sent ? "Done" : "Cancel") { dismiss() }
                }
            }
            .disabled(isSubmitting)
        }
    }

    private func submit() async {
        guard canSubmit, !isSubmitting else { return }
        errorMessage = nil
        sent = false
        isSubmitting = true
        defer { isSubmitting = false }
        do {
            try await rootViewModel.requestPasswordResetLink(
                usernameOrEmail: who.trimmingCharacters(in: .whitespacesAndNewlines), captchaToken: captchaToken
            )
            sent = true
            captchaToken = nil // a solved token is spent whatever happened next
            CaptchaSlotView.reset(rootViewModel, token: &captchaToken)
        } catch {
            errorMessage = AccountFormMessages.forgotPassword(AccountRefusal(error))
            CaptchaSlotView.reset(rootViewModel, token: &captchaToken)
        }
    }
}
#endif
