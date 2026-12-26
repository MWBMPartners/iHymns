// EditProfileView.swift
// IHFeatures
//
// ELI5: The "Edit profile" screen: change the name other people see, and change the email address. Changing
// the address asks you to prove it is you (your password, or a 6-digit code emailed to your current address),
// and the new address shows as "Not confirmed yet" until you open the link we send to it.
//
// DETAILED: #2300 phase A3 (mirrors web W0, `includes/pages/settings.php` profile form and
// `auth_update_profile`). iPhone, iPad, Mac and Vision only.
//  - Every call goes through `AppRootViewModel` (`saveProfile`, `requestEmailProofCode`); nothing here touches
//    a sign-in, a token or the Keychain (rules #56, #60).
//  - Refusals are worded from `AccountRefusal` (status plus reason word) by `AccountProfileMessages` (rule #35).
//  - The Apple proof (`AccountProof.apple`) is not offered: this app has no Sign in with Apple yet. An account
//    with no password (`hasPassword == false`) is offered the emailed code only.
//  - A paused site (`app_status.accountWrites == false`) is said plainly and Save stays available, because the
//    status can be out of date; the server's 409 `account_writes_off_here` is read the same way.
//  - Standard Form rows and system fonts, so Larger Text works; every control has a label and a hint.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHModels
import SwiftUI

struct EditProfileView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    private enum ProofMode: String, CaseIterable, Identifiable {
        case password = "Password"
        case emailCode = "Email code"
        var id: String { rawValue }
    }

    @State private var displayName = ""
    @State private var email = ""
    @State private var loaded = false
    @State private var proofMode: ProofMode = .password
    @State private var password = ""
    @State private var code = ""
    @State private var codeAsked = false
    @State private var isBusy = false
    @State private var problem: String?
    @State private var notice: String?

    private var user: AuthUser? { rootViewModel.currentUser }
    private var emailIsChanging: Bool { AccountProfileRules.emailChanged(old: user?.email, new: email) }
    private var canUsePassword: Bool { user?.hasPassword != false }
    private var proofReady: Bool {
        switch proofMode {
        case .password: return !password.isEmpty
        case .emailCode: return code.trimmingCharacters(in: .whitespaces).count == 6
        }
    }
    private var canSave: Bool {
        !AccountProfileRules.trimmedDisplayName(displayName).isEmpty && (!emailIsChanging || proofReady)
    }

    var body: some View {
        NavigationStack {
            Form {
                if rootViewModel.savingToAccountsIsPaused {
                    Section { Text(AccountProfileMessages.pausedHere).foregroundStyle(.secondary) }
                }

                Section {
                    TextField("Display name", text: $displayName)
                        #if os(iOS) || os(visionOS)
                        .textContentType(.name)
                        #endif
                        .accessibilityHint("The name other people see. It cannot be empty.")
                } header: {
                    Text("Name")
                }

                Section {
                    TextField("Email address", text: $email)
                        #if os(iOS) || os(visionOS)
                        .textInputAutocapitalization(.never)
                        .keyboardType(.emailAddress)
                        .textContentType(.emailAddress)
                        #endif
                        .autocorrectionDisabled()
                        .accessibilityHint("We use it to email you a link if you forget your password.")
                    if let user, user.email?.isEmpty == false, user.emailVerified == false, !emailIsChanging {
                        Label("Not confirmed yet. Open the link we emailed you to confirm it.", systemImage: "envelope.badge")
                            .foregroundStyle(.secondary)
                            .accessibilityElement(children: .combine)
                    }
                } header: {
                    Text("Email address")
                } footer: {
                    Text("Changing it asks you to prove it is you. The new address shows as not confirmed until you open the link we email to it, and we also tell your old address.")
                }

                if emailIsChanging { proofSection }

                ProfileResultSection(problem: problem, notice: notice)

                Section {
                    Button {
                        Task { await save() }
                    } label: {
                        HStack {
                            Spacer()
                            if isBusy { ProgressView() } else { Text("Save Profile") }
                            Spacer()
                        }
                        .ihBusyName("Save Profile", isBusy: isBusy)
                    }
                    .disabled(!canSave || isBusy)
                    .accessibilityHint(canSave ? "" : "Give a display name, and prove it is you if you changed the email address.")
                }
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle("Edit Profile")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Done") { dismiss() }
                }
            }
            .disabled(isBusy)
            .task {
                if rootViewModel.currentUser == nil { await rootViewModel.refreshCurrentUser() }
                fillIfNeeded()
            }
        }
        .ihProfileSheetSize()
    }

    @ViewBuilder
    private var proofSection: some View {
        Section {
            if canUsePassword {
                Picker("Prove it is you with", selection: $proofMode) {
                    ForEach(ProofMode.allCases) { Text($0.rawValue).tag($0) }
                }
                .pickerStyle(.segmented)
                .accessibilityHint("Choose how to prove it is you before the address changes.")
                .onChange(of: proofMode) { _, _ in problem = nil }
            }
            if proofMode == .password && canUsePassword {
                SecureField("Current password", text: $password)
                    #if os(iOS) || os(visionOS)
                    .textContentType(.password)
                    #endif
                    .accessibilityHint("Your current password.")
            } else {
                Button(codeAsked ? "Send a New Code" : "Email Me a Code") {
                    Task { await askForCode() }
                }
                .disabled(isBusy)
                .accessibilityHint("Emails a 6-digit code to your current address.")
                if codeAsked {
                    TextField("6-digit code", text: $code)
                        #if os(iOS) || os(visionOS)
                        .keyboardType(.numberPad)
                        .textContentType(.oneTimeCode)
                        #endif
                        .accessibilityHint("The code we emailed to your current address.")
                }
            }
        } header: {
            Text("Prove it is you")
        }
    }

    private func fillIfNeeded() {
        guard !loaded, let user else { return }
        loaded = true
        displayName = user.displayName
        email = user.email ?? ""
        if user.hasPassword == false { proofMode = .emailCode }
    }

    private func askForCode() async {
        problem = nil
        notice = nil
        isBusy = true
        defer { isBusy = false }
        do {
            if try await rootViewModel.requestEmailProofCode() {
                codeAsked = true
                notice = AccountProfileMessages.emailCodeAsked
            } else {
                problem = "We do not have your current address on this device. Please use your password."
            }
        } catch {
            problem = AccountProfileMessages.emailCodeNotSent(AccountRefusal(error))
        }
    }

    private func save() async {
        problem = nil
        notice = nil
        if let message = AccountProfileRules.displayNameProblem(displayName) { problem = message; return }
        let changing = emailIsChanging
        if changing, let message = AccountFormRules.emailProblem(email) { problem = message; return }
        isBusy = true
        defer { isBusy = false }
        let proof: AccountProof? = changing
            ? (proofMode == .emailCode || !canUsePassword ? .emailCode(code.trimmingCharacters(in: .whitespaces)) : .password(password))
            : nil
        do {
            let saved = try await rootViewModel.saveProfile(
                displayName: AccountProfileRules.trimmedDisplayName(displayName),
                email: changing ? AccountFormRules.normalisedEmail(email) : nil,
                proof: proof
            )
            displayName = saved.displayName
            email = saved.email ?? email
            password = ""
            code = ""
            codeAsked = false
            notice = changing && saved.emailVerified == false
                ? AccountProfileMessages.emailNotConfirmed(saved.email ?? "")
                : AccountProfileMessages.savedProfile
        } catch {
            problem = AccountProfileMessages.editProfile(AccountRefusal(error))
        }
    }
}
#endif
