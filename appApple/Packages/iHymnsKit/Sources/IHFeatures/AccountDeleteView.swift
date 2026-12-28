// AccountDeleteView.swift
// IHFeatures
//
// ELI5: The "permanently delete my account" screen — a clear warning, then
// asks you to prove it's really you (your password, or a one-time code
// emailed to you) before deleting anything. Only once that's confirmed does
// it actually delete the account.
//
// DETAILED: In-app account deletion task (#1477, App Review §5.1.1(v)).
// Deliberately REUSES `LoginView`'s two re-auth affordances rather than
// inventing a third UI pattern for what is, mechanically, the same "prove
// who you are" interaction:
//   - A segmented `Picker` choosing the re-auth method — mirrors
//     `LoginView`'s `LoginMode` picker exactly.
//   - The "email code" method is the SAME two-step flow `LoginView
//     .emailCodeFields` establishes: enter an email, `AppRootViewModel
//     .requestEmailLoginCode(email:)` sends a 6-digit code (this is the
//     unauthenticated `?action=auth_email_login_request` call, unchanged
//     from `LoginView`'s own use of it), then enter that code. The email
//     the user types here MUST be their account's own registered address —
//     `api.php`'s `case 'account_delete'` re-auth rung validates the
//     submitted code against `tblUsers.Email` for the SIGNED-IN account, not
//     whatever address the request happened to be sent to. This is the same
//     trust assumption `LoginView`'s existing "sign in with email code" flow
//     already makes (the user must know their own account email); `AuthUser`
//     (the `auth_me` response `IHModels/AuthSession.swift` models) carries no
//     `email` field for this screen to pre-fill from, so asking is the only
//     option without a backend contract change, which is out of scope here.
//
// #2300 phase A7 UPDATE (the web's W10, decisions D-035 and D-049): where `app_status` says `accountDeletion` is true the
// screen first offers "Delete in 30 days" (ticked first) and "Delete now". The 30-day choice keeps the account for 30
// days; signing in again before the date cancels it; the date is stated plainly after the server says yes (UTC date with the
// label, and "write the date down" when there is no email address). Where the server does not offer it, only the older
// "Delete now" is shown and no `when` is sent, so an app older or newer than the server keeps working. Before anything is
// asked of the server, waiting changes are sent and the rest asked about (the same question as sign-out, rule #54).
// Refusals are worded from HTTP status plus reason word through `AccountDeletionRules` (409 `recent_account_help` is the
// 7-day hold after a password reset or an email change; `graceOffered` is read from `app_status.accountDeletion`, which the
// server computes with the same function). Proof is the password or the emailed code; there is no Sign in with Apple proof
// because the app has no such sign-in (owner question in the handoff).
//
// Presented as a sheet from `AccountView`'s "Danger Zone" section. Every
// failure renders via `APIError.accountDeleteUserFacingMessage`
// (`APIError+UserFacing.swift`) — DISTINCT from `LoginView`'s
// `userFacingMessage` because 401/429/409 need account-deletion-specific
// wording (see that property's own doc comment).
import IHAPI
import IHModels
import SwiftUI

/// Which credential the user is proving their identity with — mirrors
/// `LoginView`'s private `LoginMode`.
private enum DeleteAccountReauthMode: String, CaseIterable, Identifiable {
    case password = "Password"
    case emailCode = "Email Code"
    var id: String { rawValue }
}

/// Which step of the email-code re-auth flow is showing — mirrors
/// `LoginView`'s private `EmailCodeStep`.
private enum DeleteAccountEmailCodeStep {
    case requestCode
    case enterCode(email: String)
}

/// Which screen this view is currently showing — the warning + re-auth
/// form, or the post-deletion confirmation.
private enum DeleteAccountStep {
    case confirm
    case succeeded(AccountDeletionResult, hasEmail: Bool)
}

/// The account-deletion screen: an irreversible-action warning, a
/// re-authentication step, and (on success) a confirmation that the account
/// is gone.
public struct AccountDeleteView: View {
    private let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var step: DeleteAccountStep = .confirm
    @State private var reauthMode: DeleteAccountReauthMode = .password

    // Password mode field.
    @State private var password = ""

    // Email-code mode fields/step.
    @State private var emailCodeStep: DeleteAccountEmailCodeStep = .requestCode
    @State private var email = ""
    @State private var code = ""
    @State private var emailRequestConfirmation: String?

    @State private var isSubmitting = false
    @State private var errorMessage: String?
    @State private var needsSavedSignInRemoval = false

    // #2300 A7: which deletion, the question before it, and the unsent-changes question.
    @State private var choice: AccountDeleteWhen
    @State private var isConfirming = false
    @State private var unsent: UnsentChanges?
    @State private var unsentRetries = 0

    public init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
        _choice = State(initialValue: AccountDeletionRules.defaultChoice(offersThirtyDay: rootViewModel.offersThirtyDayDeletion))
    }

    /// The 30-day choice is shown only where the site offers it.
    private var offersThirtyDay: Bool { rootViewModel.offersThirtyDayDeletion }

    /// An account with no password can only prove itself with an emailed code.
    private var passwordAvailable: Bool { rootViewModel.currentUser?.hasPassword != false }

    public var body: some View {
        NavigationStack {
            Group {
                switch step {
                case .confirm:
                    confirmForm
                case .succeeded(let result, let hasEmail):
                    succeededView(result, hasEmail: hasEmail)
                }
            }
            .navigationTitle(AccountDeletionRules.screenTitle)
            .toolbar {
                if case .confirm = step {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Cancel") { dismiss() }
                    }
                }
            }
            .disabled(isSubmitting)
            // The site's answer about 30-day deletion can arrive or change while this screen is open.
            .onChange(of: offersThirtyDay) { _, offered in
                choice = AccountDeletionRules.defaultChoice(offersThirtyDay: offered)
            }
            .onAppear {
                if email.isEmpty, let known = rootViewModel.currentUser?.email { email = known }
                if !passwordAvailable { reauthMode = .emailCode }
            }
        }
        // Prevents an accidental swipe-to-dismiss mid-submission from
        // leaving the caller uncertain whether the delete actually went
        // through — mirrors the `.disabled(isSubmitting)` guard on every
        // button below.
        // gesture-ok: only while the delete request is in flight; swipe-down works again once it finishes (#2404)
        .interactiveDismissDisabled(isSubmitting)
    }

    // MARK: - Confirm + re-auth

    @ViewBuilder
    private var confirmForm: some View {
        Form {
            Section {
                Label("This action is permanent once it is carried out.", systemImage: "exclamationmark.triangle.fill")
                    .foregroundStyle(.red)
                Text(AccountDeletionRules.warningLine)
                    .font(.footnote)
                    .foregroundStyle(.secondary)
            }

            if offersThirtyDay {
                Section {
                    Picker("When to delete", selection: $choice) {
                        Text(AccountDeletionRules.thirtyDayLabel).tag(AccountDeleteWhen.grace)
                        Text(AccountDeletionRules.nowLabel).tag(AccountDeleteWhen.now)
                    }
                    .pickerStyle(.inline)
                    .accessibilityHint("Delete in 30 days keeps your account for 30 days so you can change your mind. Delete now erases it straight away.")
                    .onChange(of: choice) { _, _ in errorMessage = nil }
                } footer: {
                    Text(choice == .grace ? AccountDeletionRules.thirtyDayExplanation : AccountDeletionRules.nowExplanation)
                }
            } else {
                Section {
                    Text(AccountDeletionRules.nowExplanation)
                        .font(.footnote)
                        .foregroundStyle(.secondary)
                }
            }

            if passwordAvailable {
            Section {
                Picker("Re-authenticate with", selection: $reauthMode) {
                    ForEach(DeleteAccountReauthMode.allCases) { option in
                        Text(option.rawValue).tag(option)
                    }
                }
                // `.segmented` is UNAVAILABLE on watchOS (#1549) — this
                // screen is never shown on the watch (`iHymnsWatch` links the
                // whole IHFeatures target, so it must still COMPILE there);
                // `.automatic` is a compile-only fallback, non-watch keeps
                // `.segmented` unchanged.
                #if os(watchOS)
                .pickerStyle(.automatic)
                #else
                .pickerStyle(.segmented)
                #endif
                .accessibilityHint("Choose how to prove it is you before the account is deleted.")
                .onChange(of: reauthMode) { _, _ in errorMessage = nil }
            }
            }

            switch reauthMode {
            case .password:
                passwordFields
            case .emailCode:
                emailCodeFields
            }

            if let errorMessage {
                Section {
                    Text(errorMessage)
                        .foregroundStyle(.red)
                        .ihProblemLabel(errorMessage)
                }
            }
        }
        .ihAnnounce(errorMessage)
        .confirmationDialog(
            AccountDeletionRules.confirmTitle(choice),
            isPresented: $isConfirming,
            titleVisibility: .visible
        ) {
            Button(choice == .grace ? AccountDeletionRules.thirtyDayLabel : AccountDeletionRules.nowLabel, role: .destructive) {
                Task { await performDelete(discardUnsent: false) }
            }
            Button("Cancel", role: .cancel) {}
        } message: {
            Text(AccountDeletionRules.confirmMessage(choice))
        }
        .confirmationDialog(
            "Some changes have not reached your account",
            isPresented: Binding(get: { unsent != nil }, set: { if !$0 { unsent = nil } }),
            titleVisibility: .visible,
            presenting: unsent
        ) { _ in
            if unsentRetries < 3 {
                Button("Try again") {
                    unsentRetries += 1
                    Task { await performDelete(discardUnsent: false) }
                }
            }
            Button("Delete Anyway", role: .destructive) { Task { await performDelete(discardUnsent: true) } }
            Button("Cancel", role: .cancel) { unsentRetries = 0 }
        } message: { pending in
            Text(AccountDeletionRules.unsentMessage(pending))
        }
    }

    // MARK: - Password mode

    @ViewBuilder
    private var passwordFields: some View {
        Section {
            SecureField("Current password", text: $password)
        }
        Section {
            Button(role: .destructive) {
                isConfirming = true
            } label: {
                submitLabel(deleteButtonTitle)
            }
            .disabled(password.isEmpty)
            .accessibilityHint(password.isEmpty ? "Enter your current password first." : deleteButtonHint)
        }
    }

    // MARK: - Email-code mode

    @ViewBuilder
    private var emailCodeFields: some View {
        switch emailCodeStep {
        case .requestCode:
            Section {
                TextField("Email address", text: $email)
                    #if os(iOS) || os(visionOS)
                    .textInputAutocapitalization(.never)
                    .keyboardType(.emailAddress)
                    #endif
                    .autocorrectionDisabled()
            }
            Section {
                Button {
                    Task { await requestEmailCode() }
                } label: {
                    submitLabel("Send Code")
                }
                .disabled(email.trimmingCharacters(in: .whitespaces).isEmpty)
            }

        case .enterCode(let sentTo):
            Section {
                if let emailRequestConfirmation {
                    Text(emailRequestConfirmation)
                        .foregroundStyle(.secondary)
                }
                Text("Enter the 6-digit code sent to \(sentTo).")
                TextField("6-digit code", text: $code)
                    #if os(iOS) || os(visionOS)
                    .keyboardType(.numberPad)
                    #endif
            }
            Section {
                Button(role: .destructive) {
                    isConfirming = true
                } label: {
                    submitLabel(deleteButtonTitle)
                }
                .disabled(code.trimmingCharacters(in: .whitespaces).count != 6)
                .accessibilityHint(deleteButtonHint)

                Button("Use a Different Email") {
                    emailCodeStep = .requestCode
                    code = ""
                    errorMessage = nil
                    emailRequestConfirmation = nil
                }
                .accessibilityHint("Goes back so you can ask for a new code.")
            }
        }
    }

    private func requestEmailCode() async {
        errorMessage = nil
        isSubmitting = true
        defer { isSubmitting = false }
        do {
            _ = try await rootViewModel.requestEmailLoginCode(email: email)
            emailRequestConfirmation = AccountDeletionRules.codeSentNotice(email: email)
            emailCodeStep = .enterCode(email: email)
        } catch let error as APIError {
            errorMessage = error.userFacingMessage
        } catch {
            errorMessage = "Something went wrong requesting a code. Please try again."
        }
    }

    // MARK: - Shared submit

    private var deleteButtonTitle: String {
        choice == .grace ? AccountDeletionRules.thirtyDayLabel : "Delete Now"
    }

    private var deleteButtonHint: String {
        choice == .grace
            ? "Asks you to confirm, then schedules your account for deletion in 30 days. Signing in again before then cancels it."
            : "Asks you to confirm, then deletes your account for good. This cannot be undone."
    }

    /// The proof the person typed: the password, or the emailed code.
    private var proof: AccountProof {
        reauthMode == .password ? .password(password) : .emailCode(code.trimmingCharacters(in: .whitespaces))
    }

    /// Runs `rootViewModel.deleteAccount(proof:when:discardUnsent:)` and, on success, shows what the server did. Waiting
    /// changes are sent first and, if any cannot be, the person is asked (nothing has been asked of the server yet). A failure
    /// leaves `step` at `.confirm` with `errorMessage` set: `AppRootViewModel.deleteAccount` leaves local state untouched
    /// on every failure, so staying here and trying again is always correct.
    private func performDelete(discardUnsent: Bool) async {
        errorMessage = nil
        isSubmitting = true
        defer { isSubmitting = false }
        // Read before the deletion clears who is signed in.
        let hasEmail = !(rootViewModel.currentUser?.email ?? "").isEmpty
        do {
            let result = try await rootViewModel.deleteAccount(proof: proof, when: choice, discardUnsent: discardUnsent)
            needsSavedSignInRemoval = await rootViewModel.needsSavedSignInRemoval()
            step = .succeeded(result, hasEmail: hasEmail)
        } catch let blocked as SignOutBlockedByUnsentChanges {
            unsent = blocked.unsent
        } catch {
            let refusal = AccountRefusal(error)
            errorMessage = AccountDeletionRules.failureMessage(refusal, graceOffered: offersThirtyDay)
            // The 7-day hold refuses "Delete now" but allows the 30-day choice: move the person to it.
            if refusal.matches(409, .recentAccountHelp), offersThirtyDay { choice = .grace }
        }
    }

    // MARK: - Succeeded

    @ViewBuilder
    private func succeededView(_ result: AccountDeletionResult, hasEmail: Bool) -> some View {
        ContentUnavailableView {
            Label(
                result.scheduled ? AccountDeletionRules.scheduledTitle : AccountDeletionRules.deletedTitle,
                systemImage: result.scheduled ? "calendar.badge.clock" : "checkmark.circle.fill"
            )
        } description: {
            if result.scheduled {
                Text(AccountDeletionRules.scheduledMessage(dueAt: result.deletionDueAt, hasEmail: hasEmail))
            } else {
                Text(AccountDeletionRules.deletedLine)
            }
            if needsSavedSignInRemoval {
                Text("This device could not remove the old saved sign-in. You can retry removing it from Account.")
            }
        } actions: {
            Button("Done") { dismiss() }
                .buttonStyle(.borderedProminent)
        }
    }

    // MARK: - Shared

    @ViewBuilder
    private func submitLabel(_ title: String) -> some View {
        HStack {
            Spacer()
            if isSubmitting {
                ProgressView()
            } else {
                Text(title)
            }
            Spacer()
        }
        .ihBusyName(title, isBusy: isSubmitting)
    }
}
