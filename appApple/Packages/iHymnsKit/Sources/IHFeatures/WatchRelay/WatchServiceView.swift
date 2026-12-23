// WatchServiceView.swift
// IHFeatures/WatchRelay
//
// ELI5: The watch screen for a service: a big "Song 3 of 7", what comes next, and two big buttons that move the
// leader's service. Turn the Digital Crown to page too. Each move taps your wrist. When the watch screen dims
// (always-on) it keeps only the two lines of words, in plain bright type.
//
// DETAILED (#2305 phase A4; D-037, D-038; public-domain titles D-017..D-020). Rides the EXISTING watch link:
// `WatchRelayCommand.servicePrevious/.serviceNext` go through `WatchRemoteController.send` like every other
// button, the phone's set-list pager does the move, and the answer carries the new place. Stateless like the
// TV remote (nothing changes on this screen until the phone says so). The next title is only ever what the phone
// sent (already filtered), so a limited build shows "Next: song 4 of 7". `#if os(watchOS)` like its siblings.
//
// Watch-clean controls only: Button, Text, VStack, NavigationLink, `digitalCrownRotation`. VoiceOver reads the
// position and next line as ONE element, the buttons carry their own labels, and each move is announced.
import IHLive
import SwiftUI
#if os(watchOS) && canImport(WatchConnectivity)

struct WatchServiceView<TVRemote: View>: View {
    let controller: WatchRemoteController
    let display: WatchServiceDisplay
    @ViewBuilder let tvRemote: () -> TVRemote

    @Environment(\.isLuminanceReduced) private var isDimmed
    @State private var crown = 0.0
    @State private var crownPager = CrownPager()

    var body: some View {
        ScrollView {
            VStack(spacing: 8) {
                VStack(spacing: 2) {
                    Text(display.positionText)
                        .font(.title3.weight(.semibold))
                        .minimumScaleFactor(0.7)
                    Text(display.nextText)
                        .font(.footnote)
                        .foregroundStyle(isDimmed ? .white : .secondary)
                        .lineLimit(3)
                        .multilineTextAlignment(.center)
                }
                .frame(maxWidth: .infinity)
                .accessibilityElement(children: .combine)
                .accessibilityLabel(display.accessibilityLabel)
                .accessibilityAddTraits(.isHeader)

                if let notice = controller.transientNotice {
                    Text(notice)
                        .font(.caption2)
                        .foregroundStyle(.secondary)
                        .multilineTextAlignment(.center)
                }

                // Dimmed (always-on): the words only. The buttons come back the moment the wrist is raised.
                if !isDimmed {
                    HStack(spacing: 8) {
                        stepButton(display.previousLabel, "chevron.left", enabled: display.canPrevious) {
                            controller.send(.servicePrevious)
                        }
                        stepButton(display.nextLabel, "chevron.right", enabled: display.canNext) {
                            controller.send(.serviceNext)
                        }
                    }
                    NavigationLink("TV remote") { tvRemote() }
                        .font(.footnote)
                }
            }
            .padding(.horizontal, 2)
        }
        .focusable()
        .digitalCrownRotation(
            $crown, from: -1_000_000, through: 1_000_000, by: 1, sensitivity: .low,
            isContinuous: false, isHapticFeedbackEnabled: false
        )
        .onChange(of: crown) { _, value in
            guard let step = crownPager.consume(value) else { return }
            controller.send(step == .next ? .serviceNext : .servicePrevious)
        }
        .sensoryFeedback(.selection, trigger: controller.serviceMoveTick)
        .sensoryFeedback(.warning, trigger: controller.serviceEdgeTick)
        .onChange(of: display.positionText) { _, _ in
            AccessibilityNotification.Announcement(display.announcement).post()
        }
    }

    private func stepButton(
        _ label: String, _ systemImage: String, enabled: Bool, action: @escaping () -> Void
    ) -> some View {
        Button(action: action) {
            Image(systemName: systemImage)
                .font(.title3)
                .frame(maxWidth: .infinity, minHeight: 56)
        }
        .buttonStyle(.borderedProminent)
        .disabled(!enabled)
        .accessibilityLabel(label)
    }
}
#endif
