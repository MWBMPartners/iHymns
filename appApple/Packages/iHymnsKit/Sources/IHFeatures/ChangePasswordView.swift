// ChangePasswordView.swift
// IHFeatures
//
// ELI5: The "Change password" screen. Type your current password and the new one twice. When it works, your
// other devices are signed out (they need the new password) and THIS device stays signed in.
//
// DETAILED: #2300 phase A3 (mirrors web W4 and `auth_change_password`). iPhone, iPad, Mac and Vision only.
//  - Goes through `AppRootViewModel.changePassword`, which never calls the session controller, never reads or
//    clears the token and never signs out, so a success or a failure leaves this device signed in (rule #56).
//    The server keeps this device's own sign-in when it ends the others.
//  - A bare 401 means "wrong current password" or "this sign-in ended"; the view model tells them apart and
//    throws `ChangePasswordFailure`. Other refusals are worded from `AccountRefusal` (rule #35).
//  - No account sign-in method is shown here for an account with no password: such an account has no current
//    password to give, so the screen is shown only when `hasPassword` is not false (see `AccountView`).
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import SwiftUI

struct ChangePasswordView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var current = ""
    @State private var new = ""
    @State private var again = ""
    @State private var isBusy = false
    @State private var problem: String?
    @State private var notice: String?

    private var canSubmit: Bool { !current.isEmpty && !new.isEmpty && !again.isEmpty }

    var body: some View {
        NavigationStack {
            Form {
                if rootViewModel.savingToAccountsIsPaused {
                    Section { Text(AccountProfileMessages.pausedHere).foregroundStyle(.secondary) }
                }
                Section {
                    SecureField("Current password", text: $current)
                        #if os(iOS) || os(visionOS)
                        .textContentType(.password)
                        #endif
                        .accessibilityHint("The password you use now.")
                    SecureField("New password", text: $new)
                        #if os(iOS) || os(visionOS)
                        .textContentType(.newPassword)
                        #endif
                        .accessibilityHint("Between 8 and 128 characters.")
                    SecureField("New password again", text: $again)
                        #if os(iOS) || os(visionOS)
                        .textContentType(.newPassword)
                        #endif
                        .accessibilityHint("Type the new password a second time.")
                        .onSubmit { Task { await submit() } }
                } footer: {
                    Text("Your new password needs to be between 8 and 128 characters long. Changing it signs out your other devices, which will need the new password. This device stays signed in.")
                }

                ProfileResultSection(problem: problem, notice: notice)

                Section {
                    Button {
                        Task { await submit() }
                    } label: {
                        HStack {
                            Spacer()
                            if isBusy { ProgressView() } else { Text("Change Password") }
                            Spacer()
                        }
                        .ihBusyName("Change Password", isBusy: isBusy)
                    }
                    .disabled(!canSubmit || isBusy)
                    .accessibilityHint(canSubmit ? "" : "Fill in all three password fields first.")
                }
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle("Change Password")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Done") { dismiss() }
                }
            }
            .disabled(isBusy)
        }
        .ihProfileSheetSize()
    }

    private func submit() async {
        guard canSubmit, !isBusy else { return }
        problem = nil
        notice = nil
        if let message = AccountProfileRules.changePasswordProblem(current: current, new: new, again: again) {
            problem = message
            return
        }
        isBusy = true
        defer { isBusy = false }
        do {
            try await rootViewModel.changePassword(current: current, new: new)
            current = ""
            new = ""
            again = ""
            notice = AccountProfileMessages.passwordChanged
        } catch ChangePasswordFailure.wrongCurrentPassword {
            problem = AccountProfileMessages.wrongCurrentPassword
        } catch ChangePasswordFailure.thisSignInEnded {
            problem = AccountProfileMessages.thisSignInEnded
        } catch {
            problem = AccountProfileMessages.changePassword(AccountRefusal(error))
        }
    }
}
#endif
