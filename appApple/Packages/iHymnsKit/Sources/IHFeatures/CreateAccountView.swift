// CreateAccountView.swift
// IHFeatures
//
// ELI5: The "Create account" screen. It says what you get, asks for a username,
// an email address (needed, so a forgotten password can be sorted out) and a
// password, and signs this device in when it works.
//
// DETAILED: #2300 phase A2 (mirrors web W2, `js/modules/auth-window.js`). iPhone, iPad, Mac and Vision only;
// Apple TV signs in by code or phone and Apple Watch shows status, so neither gets a typing screen.
//  - Sign-in after joining goes through `AppRootViewModel.register`, which uses the ONE session controller
//    (rule #56), so this device gets its own sign-in.
//  - A refusal is read by status plus reason word (`AccountRefusal`, `AccountFormMessages`), never by the
//    server's sentence (rule #35).
//  - Standard Form rows and system fonts only, so Larger Text works; every control has a label, and
//    problems are read aloud (`ihAnnounce`).
//  - Nothing here opens the website (D-036) and nothing touches the Keychain (rule #60).
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHAuth
import IHModels
import SwiftUI

struct CreateAccountView: View {
    let rootViewModel: AppRootViewModel
    /// Called after the account is made and this device is signed in, so the sign-in sheet behind can close.
    let onCreated: () -> Void

    @Environment(\.dismiss) private var dismiss

    @State private var displayName = ""
    @State private var username = ""
    @State private var email = ""
    @State private var password = ""
    @State private var isSubmitting = false
    @State private var errorMessage: String?
    @State private var captchaToken: String?

    private var canSubmit: Bool {
        !username.trimmingCharacters(in: .whitespaces).isEmpty
            && !email.trimmingCharacters(in: .whitespaces).isEmpty && !password.isEmpty
    }

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    Text("Your favourites and set lists on every device you sign in on")
                    Text("Sharing set lists with other people")
                    Text("Updates on song requests you send")
                } header: {
                    Text("What you get")
                }
                .accessibilityElement(children: .contain)

                Section {
                    TextField("Display name (optional)", text: $displayName)
                        #if os(iOS) || os(visionOS)
                        .textContentType(.name)
                        #endif
                        .accessibilityHint("The name other people see. You can leave this empty.")
                    TextField("Username", text: $username)
                        #if os(iOS) || os(visionOS)
                        .textInputAutocapitalization(.never)
                        .textContentType(.username)
                        #endif
                        .autocorrectionDisabled()
                        .accessibilityHint("At least 3 letters, numbers, dots, dashes or underscores.")
                    TextField("Email address (required)", text: $email)
                        #if os(iOS) || os(visionOS)
                        .textInputAutocapitalization(.never)
                        .keyboardType(.emailAddress)
                        .textContentType(.emailAddress)
                        #endif
                        .autocorrectionDisabled()
                        .accessibilityHint("Required. We use it to email you a link if you forget your password.")
                    SecureField("Password", text: $password)
                        #if os(iOS) || os(visionOS)
                        .textContentType(.newPassword)
                        #endif
                        .accessibilityHint("Between 8 and 128 characters.")
                        .onSubmit { Task { await submit() } }
                } footer: {
                    Text("We use your email address to send you a link if you forget your password. Your password needs to be between 8 and 128 characters long.")
                }

                CaptchaSlotView(rootViewModel: rootViewModel, form: CaptchaConfig.registrationFormKey, token: $captchaToken)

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
                            if isSubmitting { ProgressView() } else { Text("Create Account") }
                            Spacer()
                        }
                        .ihBusyName("Create Account", isBusy: isSubmitting)
                    }
                    .disabled(!canSubmit || isSubmitting)
                    .accessibilityHint(canSubmit ? "" : "Fill in your username, email address and password first.")
                }
            }
            .ihAnnounce(errorMessage)
            .navigationTitle("Create Account")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { dismiss() }
                }
            }
            .disabled(isSubmitting)
        }
    }

    private func submit() async {
        guard canSubmit, !isSubmitting else { return }
        errorMessage = nil
        if let problem = AccountFormRules.createAccountProblem(username: username, email: email, password: password) {
            errorMessage = problem
            return
        }
        isSubmitting = true
        defer { isSubmitting = false }
        let name = displayName.trimmingCharacters(in: .whitespacesAndNewlines)
        do {
            try await rootViewModel.register(
                username: AccountFormRules.normalisedUsername(username),
                password: password,
                displayName: name.isEmpty ? nil : name,
                email: AccountFormRules.normalisedEmail(email),
                captchaToken: captchaToken
            )
            onCreated()
            dismiss()
        } catch is SessionControllerError {
            errorMessage = AccountFormMessages.createAccountSignInFailed
            CaptchaSlotView.reset(rootViewModel, token: &captchaToken)
        } catch {
            errorMessage = AccountFormMessages.createAccount(AccountRefusal(error))
            CaptchaSlotView.reset(rootViewModel, token: &captchaToken)
        }
    }
}
#endif
