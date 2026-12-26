// DeletionCancelledNotice.swift
// IHFeatures
//
// ELI5: If you asked to delete your account in 30 days, then signed in again before the date, the server cancels the
// deletion. This shows one friendly message saying so, so nobody is left wondering.
//
// DETAILED: #2300 phase A7 (the web's W10 `deletion_cancelled`). The sign-in answer carries `deletion_cancelled` only on
// the one sign-in that cancelled a waiting deletion. `SessionController` remembers it for one read, the two hand sign-ins
// in `AppRootViewModel+Auth.swift` move it to `syncMonitor.deletionCancelledNotice`, and this modifier shows an alert with
// a single "OK" button. It is attached once, high up (`RootContainerView`), so it shows wherever the sign-in was made.
import SwiftUI

extension View {
    /// Shows the "Your deletion was cancelled" message once, after a sign-in that cancelled a waiting deletion.
    public func deletionCancelledNotice(_ rootViewModel: AppRootViewModel) -> some View {
        modifier(DeletionCancelledNoticeModifier(rootViewModel: rootViewModel))
    }
}

private struct DeletionCancelledNoticeModifier: ViewModifier {
    let rootViewModel: AppRootViewModel

    func body(content: Content) -> some View {
        content.alert(
            AccountDeletionRules.welcomeBackTitle,
            isPresented: Binding(
                get: { rootViewModel.syncMonitor.deletionCancelledNotice },
                set: { if !$0 { rootViewModel.dismissDeletionCancelledNotice() } }
            )
        ) {
            Button("OK", role: .cancel) {}
                .accessibilityHint("Closes this message.")
        } message: {
            Text(AccountDeletionRules.welcomeBackMessage)
        }
    }
}
