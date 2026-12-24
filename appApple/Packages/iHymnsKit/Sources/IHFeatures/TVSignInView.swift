// TVSignInView.swift
// IHFeatures
//
// ELI5: The TV's sign-in screen: a big picture to scan with your phone's camera, a short code,
// and the web address to type it at. When someone approves it on their phone, the TV signs in
// and closes this screen.
//
// DETAILED: S1 (#2333), plan `docs/plans/apple-tv-programme.md` section S1.
// The QR picture holds the address WITH the code filled in, both from the server's answer; the
// QR is made with the same CoreImage helper as the pairing picture (`PairingQRCode`, no library).
// The long device code never reaches this view (the model keeps it in a local variable).
import IHAuth
import IHDesign
import SwiftUI

struct TVSignInView: View {
    @State private var model: DeviceCodeSignInModel
    @Environment(\.dismiss) private var dismiss
    /// S2 (#2334): the TV's remote-control receiver, for "Ask <phone>". `nil` = no phone button.
    @Environment(\.tvRemoteCoordinator) private var remoteCoordinator
    @State private var askResult: Int?

    init(rootViewModel: AppRootViewModel) {
        _model = State(initialValue: rootViewModel.makeDeviceCodeSignInModel())
    }

    init(model: DeviceCodeSignInModel) {
        _model = State(initialValue: model)
    }

    var body: some View {
        VStack(spacing: 40) {
            Text("Sign in")
                .font(.largeTitle.bold())
                .accessibilityAddTraits(.isHeader)
            content
            Text(TVSignInText.accountFootnote)
                .font(.callout)
                .foregroundStyle(.secondary)
                .multilineTextAlignment(.center)
            if model.state == .denied || model.state == .failed || model.state == .unavailable {
                if model.state != .unavailable {
                    Button("Try again") { model.start() }
                }
                Button("Close") { dismiss() }
            }
        }
        .padding(60)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .onAppear { if model.state == .idle { model.start() } }
        .onDisappear { model.cancel() }
        .onChange(of: model.state) { _, newState in
            // Say every change of step once (waiting, signed in, refused, ...); the code itself is read by its own label.
            if case .waiting(let display) = newState {
                AccessibilityNotification.Announcement(
                    "Code \(TVSignInText.spokenCode(display.userCode)). Scan the picture with your phone, or go to the web address on screen."
                ).post()
            } else if let text = TVSignInText.message(for: newState) {
                AccessibilityNotification.Announcement(text).post()
            }
            if newState == .signedIn {
                // Let the person read "You are signed in" for a moment, then go back to Settings.
                Task {
                    try? await Task.sleep(for: .seconds(1.5))
                    dismiss()
                }
            }
        }
    }

    @ViewBuilder
    private var content: some View {
        if case .waiting(let display) = model.state {
            waiting(display)
        } else if let message = TVSignInText.message(for: model.state) {
            HStack(spacing: 16) {
                if model.state == .starting || model.state == .idle || model.state == .approved || model.state == .offline {
                    ProgressView()
                }
                Text(message).font(.title3)
            }
            .accessibilityElement(children: .combine)
        }
    }

    private func waiting(_ display: DeviceCodeDisplay) -> some View {
        HStack(alignment: .center, spacing: 80) {
            if let image = PairingQRCode.image(from: display.qrAddress) {
                Image(decorative: image, scale: 1)
                    .interpolation(.none)
                    .resizable()
                    .scaledToFit()
                    .frame(width: 420, height: 420)
                    .padding(24)
                    .background(Color.white, in: RoundedRectangle(cornerRadius: 24))
                    .accessibilityElement()
                    .accessibilityLabel("QR picture. Scan it with your phone to sign in this TV.")
            }
            VStack(alignment: .leading, spacing: 24) {
                Text(TVSignInText.instruction(address: display.address))
                    .font(.title3)
                Text(display.userCode)
                    .font(.system(.largeTitle, design: .monospaced, weight: .bold))
                    .accessibilityLabel("Code \(TVSignInText.spokenCode(display.userCode))")
                Text("Waiting for approval…")
                    .font(.callout)
                    .foregroundStyle(.secondary)
                askPhone(code: display.userCode)
            }
        }
    }

    /// "Ask Ruth's iPhone": sends only the short code to this TV's trusted phones. The QR picture stays
    /// on screen either way, so a closed phone app never blocks signing in.
    @ViewBuilder
    private func askPhone(code: String) -> some View {
        if let coordinator = remoteCoordinator, let title = coordinator.askPhoneButtonTitle {
            Button(title) {
                Task { askResult = await coordinator.askPhonesToApproveSignIn(userCode: code) }
            }
            if let askResult {
                Text(TVSignInText.askedPhone(count: askResult))
                    .font(.callout)
                    .foregroundStyle(.secondary)
            }
        }
    }
}
