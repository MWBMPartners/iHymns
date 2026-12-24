// TVAccountView.swift
// IHFeatures
//
// ELI5: The "Account" screen in the TV's Settings: who is signed in (or a Sign in button), a
// Sign out button, and a plain note that everyone in the room sees what this account allows.
//
// DETAILED: S1 (#2333). Sign-out goes through the same guarded `AppRootViewModel.signOut` as the
// other screens, so changes that never reached the account are not lost without asking (rule #54):
// if some are waiting, the person is asked whether to try again or sign out anyway. A failed
// local clean-up after a successful sign-out is reported and can be retried.
import IHAPI
import IHAuth
import IHModels
import SwiftUI

struct TVAccountView: View {
    let rootViewModel: AppRootViewModel
    @State private var isSigningOut = false
    @State private var message: String?
    @State private var blocked: SignOutBlockedByUnsentChanges?
    @State private var needsCleanUp = false

    var body: some View {
        List {
            Section {
                if let user = rootViewModel.currentUser, isSignedIn {
                    Text("Signed in as \(user.displayName)")
                    Button(role: .destructive) {
                        Task { await signOut(discardUnsent: false) }
                    } label: {
                        Text(isSigningOut ? "Signing out…" : "Sign out")
                    }
                    .disabled(isSigningOut)
                } else if isSignedIn {
                    Text("Signed in")
                    Button(role: .destructive) {
                        Task { await signOut(discardUnsent: false) }
                    } label: { Text("Sign out") }
                    .disabled(isSigningOut)
                } else {
                    Text(TVSignInText.signedOutSummary)
                        .foregroundStyle(.secondary)
                    NavigationLink("Sign in") { TVSignInView(rootViewModel: rootViewModel) }
                }
                if needsCleanUp {
                    Button("Finish clearing this TV") { Task { await finishCleanUp() } }
                }
                if let message { Text(message).font(.callout) }
            } footer: {
                Text(TVSignInText.accountFootnote)
            }
        }
        .navigationTitle("Account")
        // A sign-out result or problem appears as plain text; say it, since VoiceOver does not re-read a changed view.
        .onChange(of: message) { _, text in
            if let text { AccessibilityNotification.Announcement(text).post() }
        }
        .onChange(of: isSigningOut) { _, now in
            if now { AccessibilityNotification.Announcement("Signing out").post() }
        }
        .confirmationDialog(
            "Some changes have not reached your account.",
            isPresented: Binding(get: { blocked != nil }, set: { if !$0 { blocked = nil } }),
            titleVisibility: .visible
        ) {
            Button("Try again") { Task { await signOut(discardUnsent: false) } }
            Button("Sign out anyway", role: .destructive) { Task { await signOut(discardUnsent: true) } }
            Button("Cancel", role: .cancel) {}
        } message: {
            Text("Signing out now would lose them.")
        }
    }

    private var isSignedIn: Bool {
        if case .signedIn = rootViewModel.sessionState { return true }
        return false
    }

    private func signOut(discardUnsent: Bool) async {
        message = nil
        isSigningOut = true
        defer { isSigningOut = false }
        do {
            try await rootViewModel.signOut(discardUnsent: discardUnsent)
        } catch let unsent as SignOutBlockedByUnsentChanges {
            blocked = unsent
        } catch SessionControllerError.signedOutButTokenNotRemoved {
            needsCleanUp = true
            message = "You were signed out. This TV could not clear its saved sign-in, but it will not be used."
        } catch let error as SessionControllerError {
            message = error == .couldNotRecordSignOut
                ? "This TV could not save your sign-out, so you are still signed in. Please try again."
                : "Something went wrong signing out. Please try again."
        } catch let error as APIError {
            message = error.userFacingMessage
        } catch {
            message = "Something went wrong signing out. Please try again."
        }
    }

    private func finishCleanUp() async {
        do {
            try await rootViewModel.retrySavedSignInRemoval()
            needsCleanUp = false
            message = nil
        } catch {
            message = "The saved sign-in still could not be removed. Try again."
        }
    }
}
