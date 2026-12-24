// ApproveTVSheet.swift
// IHFeatures
//
// ELI5: The box that pops up on your phone when the TV asks: "Sign in <TV> as <you>? Check the
// TV shows <CODE>." You tap Approve or Not now. Nothing happens until you tap.
//
// DETAILED: S2 (#2334), plan `docs/plans/apple-tv-programme.md` section S2. Approve and Not now
// are big buttons (at least 44 points high). The code is read out letter by letter for
// VoiceOver. Approval is called ONLY from the Approve button's action (guard:
// `tests/test-apple-remote-protocol.js`): not from `.task`, `.onAppear` or a state change.
// Signed out: the sheet offers `LoginView` first, then looks the code up again.
import IHDesign
import SwiftUI

struct ApproveTVSheet: View {
    let request: TVSignInRequest
    let rootViewModel: AppRootViewModel
    let onClose: () -> Void

    @State private var model: ApproveTVSignInModel
    @State private var isShowingLogin = false

    init(request: TVSignInRequest, rootViewModel: AppRootViewModel, onClose: @escaping () -> Void) {
        self.request = request
        self.rootViewModel = rootViewModel
        self.onClose = onClose
        _model = State(initialValue: ApproveTVSignInModel(
            request: request, service: LiveTVSignInApprovalService(rootViewModel: rootViewModel)
        ))
    }

    var body: some View {
        NavigationStack {
            VStack(spacing: 20) {
                content
                    .frame(maxWidth: .infinity)
                Spacer(minLength: 0)
            }
            .padding(24)
            .navigationTitle("Sign in a TV")
            .task { await model.begin() }
            .sheet(isPresented: $isShowingLogin, onDismiss: { Task { await model.begin() } }) {
                LoginView(rootViewModel: rootViewModel)
            }
        }
    }

    @ViewBuilder
    private var content: some View {
        switch model.state {
        case .checking, .working:
            ProgressView().padding(.top, 40)
                .accessibilityLabel("Checking")
        case .signedOut:
            message(ApproveTVSignInText.signedOut)
            bigButton("Sign in", prominent: true) { isShowingLogin = true }
            bigButton("Not now", prominent: false) { onClose() }
        case .ready(let accountName, _):
            question(accountName: accountName)
            bigButton("Approve", prominent: true) { Task { await model.approve() } }
            bigButton("Not now", prominent: false) { Task { await model.notNow() } }
            Text(ApproveTVSignInText.accountNote)
                .font(.footnote).foregroundStyle(.secondary).multilineTextAlignment(.center)
        case .approved:
            message(ApproveTVSignInText.approved)
            bigButton("Done", prominent: true) { onClose() }
        case .declined:
            message(ApproveTVSignInText.declined)
            bigButton("Done", prominent: true) { onClose() }
        case .notFound:
            message(ApproveTVSignInText.notFound)
            bigButton("Close", prominent: true) { onClose() }
        case .expired:
            message(ApproveTVSignInText.expired)
            bigButton("Close", prominent: true) { onClose() }
        case .offline, .rateLimited, .failed:
            message(failureText)
            if model.state != .rateLimited {
                bigButton("Try again", prominent: true) { Task { await model.begin() } }
            }
            bigButton("Close", prominent: false) { onClose() }
        }
    }

    private var failureText: String {
        switch model.state {
        case .offline: ApproveTVSignInText.offline
        case .rateLimited: ApproveTVSignInText.rateLimited
        default: ApproveTVSignInText.failed
        }
    }

    private func question(accountName: String) -> some View {
        VStack(spacing: 12) {
            Text(ApproveTVSignInText.question(tvName: request.tvName, accountName: accountName))
                .font(.title2.bold())
                .multilineTextAlignment(.center)
                .accessibilityAddTraits(.isHeader)
            Text(ApproveTVSignInText.check(code: request.userCode))
                .font(.title3)
                .multilineTextAlignment(.center)
                .accessibilityLabel("Check the TV shows code \(spokenCode(request.userCode))")
            Text(request.userCode)
                .font(.system(.largeTitle, design: .monospaced, weight: .bold))
                .accessibilityHidden(true)
        }
    }

    private func message(_ text: String) -> some View {
        Text(text).font(.title3).multilineTextAlignment(.center).padding(.top, 24)
    }

    private func bigButton(_ title: String, prominent: Bool, action: @escaping () -> Void) -> some View {
        Group {
            if prominent {
                Button(action: action) { Text(title).frame(maxWidth: .infinity, minHeight: 44) }
                    .buttonStyle(.borderedProminent)
            } else {
                Button(action: action) { Text(title).frame(maxWidth: .infinity, minHeight: 44) }
                    .buttonStyle(.bordered)
            }
        }
        .controlSize(.large)
    }

    /// "ABCD-EFGH" read as "A B C D, E F G H".
    private func spokenCode(_ code: String) -> String {
        code.split(separator: "-").map { $0.map(String.init).joined(separator: " ") }.joined(separator: ", ")
    }
}
