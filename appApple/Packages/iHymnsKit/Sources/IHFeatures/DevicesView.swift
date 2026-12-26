// DevicesView.swift
// IHFeatures
//
// ELI5: "Your devices": every device signed in to your account, with its name and when it was last seen. This device is
// marked. You can rename a device, sign another one out, sign this one out, or sign every device out.
//
// DETAILED: #2300 phase A7 (the web's devices card, plan Part 4). iPhone, iPad, Mac and Vision only (Apple TV and Watch
// show no typing screens). The list comes from `AppRootViewModel.loadDevices()`; every problem is worded from `AccountRefusal`
// (HTTP status plus reason word, rule #35) through `AccountDevicesRules`, never from the server's sentence.
//  - Another device is signed out with `signOutOtherDevice(id:)` after a question; the row goes only once the server said yes.
//  - THIS device and "Sign Out Everywhere" use the view model's `signOut(discardUnsent:)` and `signOutEverywhere(discardUnsent:)`,
//    the same calls the Account screen uses, so the unsent-changes question (Try again up to three times / Sign out anyway /
//    Cancel, which stays signed in) cannot be skipped from here (rule #54). `SignOutBlockedByUnsentChanges` is the only
//    thing that opens it, and only an explicit `discardUnsent: true` skips it. A failed sign-out everywhere says plainly
//    that the other devices were not signed out and that this one is still signed in.
//  - "Sign Out Everywhere" is drawn only where each device has its own sign-in (`deviceSignInStatus().switchedOn`), exactly
//    as on the Account screen and the web.
//  - Every control has a label and a hint; rows read as one item with their actions; text uses system styles so Larger Text works.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHAuth
import IHModels
import SwiftUI

struct DevicesView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var devices: [SignedInDevice] = []
    @State private var isLoading = false
    @State private var hasLoaded = false
    @State private var problem: String?
    @State private var notice: String?
    @State private var deviceSigninOn = false
    @State private var busy = false
    @State private var renaming: SignedInDevice?
    @State private var renameText = ""
    @State private var signingOutOther: SignedInDevice?
    @State private var isConfirmingEverywhere = false
    @State private var unsentPrompt: UnsentPrompt?
    @State private var unsentRetries = 0

    private struct UnsentPrompt: Identifiable {
        let id = UUID()
        let everywhere: Bool
        let unsent: UnsentChanges
    }

    var body: some View {
        NavigationStack {
            List {
                if let problem {
                    Section {
                        Text(problem).foregroundStyle(.red).ihProblemLabel(problem)
                        Button("Try Again") { Task { await load() } }
                            .accessibilityHint("Loads your devices again.")
                    }
                }
                if let notice {
                    Section { Text(notice).accessibilityLabel(notice) }
                }
                if isLoading && !hasLoaded {
                    HStack {
                        ProgressView()
                        Text("Loading your devices…").foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .combine)
                } else if hasLoaded && devices.isEmpty && problem == nil {
                    Text("No devices are signed in.").foregroundStyle(.secondary)
                }
                if !devices.isEmpty {
                    Section {
                        ForEach(devices) { device in row(device) }
                    } footer: {
                        Text("Signing a device out ends its sign-in. It must sign in again to use your account.")
                    }
                }
                if deviceSigninOn && hasLoaded {
                    Section {
                        Button(role: .destructive) { isConfirmingEverywhere = true } label: { Text("Sign Out Everywhere") }
                            .disabled(busy)
                            .accessibilityHint("Asks you to confirm, then signs you out on every device including this one.")
                    }
                }
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle("Your Devices")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Done") { dismiss() } }
            }
            .task { await load() }
            .refreshable { await load() }
            // Signed out from this screen (this device or everywhere): there is nothing left to show.
            .onChange(of: rootViewModel.sessionState.isSignedIn) { _, signedIn in if !signedIn { dismiss() } }
            .alert(
                "Rename device",
                isPresented: Binding(get: { renaming != nil }, set: { if !$0 { renaming = nil } }),
                presenting: renaming
            ) { device in
                TextField("Device name", text: $renameText)
                Button("Save") { Task { await rename(device) } }
                Button("Cancel", role: .cancel) {}
            } message: { _ in
                Text("Leave it empty to go back to the automatic name.")
            }
            .confirmationDialog(
                "Sign out this device?",
                isPresented: Binding(get: { signingOutOther != nil }, set: { if !$0 { signingOutOther = nil } }),
                titleVisibility: .visible,
                presenting: signingOutOther
            ) { device in
                Button("Sign Out \(AccountDevicesRules.label(device))", role: .destructive) { Task { await signOutOther(device) } }
                Button("Cancel", role: .cancel) {}
            } message: { device in
                Text("\(AccountDevicesRules.label(device)) will need to sign in again.")
            }
            .confirmationDialog("Sign out everywhere?", isPresented: $isConfirmingEverywhere, titleVisibility: .visible) {
                Button("Sign Out Everywhere", role: .destructive) { Task { await signOutEverywhere() } }
                Button("Cancel", role: .cancel) {}
            } message: {
                Text("This signs you out on every device, including this one. You will need to sign in again on each.")
            }
            .confirmationDialog(
                "Some changes have not reached your account",
                isPresented: Binding(get: { unsentPrompt != nil }, set: { if !$0 { unsentPrompt = nil } }),
                titleVisibility: .visible,
                presenting: unsentPrompt
            ) { prompt in
                if unsentRetries < 3 {
                    Button("Try again") {
                        unsentRetries += 1
                        Task { await again(prompt, discardUnsent: false) }
                    }
                }
                Button("Sign Out Anyway", role: .destructive) { Task { await again(prompt, discardUnsent: true) } }
                Button("Cancel", role: .cancel) { unsentRetries = 0 }
            } message: { prompt in
                Text(UnsentChangesWords.message(prompt.unsent, doing: "Signing out"))
            }
        }
        .ihProfileSheetSize()
    }

    // MARK: Rows

    @ViewBuilder
    private func row(_ device: SignedInDevice) -> some View {
        let name = AccountDevicesRules.label(device)
        VStack(alignment: .leading, spacing: 6) {
            HStack(alignment: .firstTextBaseline, spacing: 8) {
                Text(name).font(.headline)
                if device.isCurrent {
                    Text("This device")
                        .font(.caption.weight(.semibold))
                        .padding(.horizontal, 6).padding(.vertical, 2)
                        .background(.thinMaterial, in: Capsule())
                        .accessibilityHidden(true) // the row's spoken summary already says it
                }
            }
            let second = AccountDevicesRules.secondaryLine(device)
            if !second.isEmpty { Text(second).font(.footnote).foregroundStyle(.secondary) }
            if let note = AccountDevicesRules.kindNote(device, deviceSigninOn: deviceSigninOn) {
                Text(note).font(.footnote).foregroundStyle(.secondary).italic()
            }
            HStack {
                Button("Rename") { renameText = device.deviceName ?? ""; renaming = device }
                    .buttonStyle(.bordered)
                    .disabled(busy)
                    .accessibilityLabel("Rename \(name)")
                    .accessibilityHint("Opens a box to give this device a name you will recognise.")
                if device.isCurrent {
                    Button("Sign Out This Device", role: .destructive) { Task { await signOutThisDevice() } }
                        .buttonStyle(.bordered)
                        .disabled(busy)
                        .accessibilityLabel("Sign out this device")
                        .accessibilityHint("Signs you out on this device only. Waiting changes are sent first.")
                } else {
                    Button("Sign Out", role: .destructive) { signingOutOther = device }
                        .buttonStyle(.bordered)
                        .disabled(busy)
                        .accessibilityLabel("Sign out \(name)")
                        .accessibilityHint("Asks you to confirm, then ends that device's sign-in.")
                }
            }
        }
        .padding(.vertical, 2)
        .accessibilityElement(children: .contain)
        .accessibilityLabel(AccountDevicesRules.spokenSummary(device))
    }

    // MARK: Actions

    private func load() async {
        guard !isLoading else { return }
        isLoading = true
        defer { isLoading = false }
        do {
            devices = try await rootViewModel.loadDevices()
            deviceSigninOn = await rootViewModel.deviceSignInStatus().switchedOn
            problem = nil
        } catch {
            problem = AccountDevicesRules.listFailure(AccountRefusal(error))
        }
        hasLoaded = true
    }

    private func rename(_ device: SignedInDevice) async {
        let name = renameText
        busy = true
        defer { busy = false }
        notice = nil
        do {
            try await rootViewModel.renameDevice(id: device.id, name: name)
            problem = nil
            await load()
        } catch {
            problem = AccountDevicesRules.renameFailure(AccountRefusal(error))
        }
    }

    private func signOutOther(_ device: SignedInDevice) async {
        busy = true
        defer { busy = false }
        notice = nil
        do {
            try await rootViewModel.signOutOtherDevice(id: device.id)
            problem = nil
            notice = "\(AccountDevicesRules.label(device)) was signed out."
            await load()
        } catch {
            problem = AccountDevicesRules.signOutFailure(AccountRefusal(error))
        }
    }

    private func signOutThisDevice(discardUnsent: Bool = false) async {
        busy = true
        defer { busy = false }
        notice = nil
        problem = nil
        do {
            try await rootViewModel.signOut(discardUnsent: discardUnsent)
        } catch let blocked as SignOutBlockedByUnsentChanges {
            unsentPrompt = UnsentPrompt(everywhere: false, unsent: blocked.unsent)
        } catch let error as SessionControllerError {
            problem = AccountDevicesRules.signOutOutcome(error, everywhere: false)
        } catch {
            problem = "Something went wrong signing out. Please try again."
        }
    }

    private func signOutEverywhere(discardUnsent: Bool = false) async {
        busy = true
        defer { busy = false }
        notice = nil
        problem = nil
        do {
            try await rootViewModel.signOutEverywhere(discardUnsent: discardUnsent)
        } catch let blocked as SignOutBlockedByUnsentChanges {
            unsentPrompt = UnsentPrompt(everywhere: true, unsent: blocked.unsent)
        } catch let error as SessionControllerError {
            problem = AccountDevicesRules.signOutOutcome(error, everywhere: true)
        } catch {
            problem = AccountDevicesRules.everywhereFailure
        }
    }

    private func again(_ prompt: UnsentPrompt, discardUnsent: Bool) async {
        if prompt.everywhere { await signOutEverywhere(discardUnsent: discardUnsent) }
        else { await signOutThisDevice(discardUnsent: discardUnsent) }
    }
}
#endif
