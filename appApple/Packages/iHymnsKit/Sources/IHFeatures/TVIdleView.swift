// TVIdleView.swift
// IHFeatures
//
// ELI5: The quiet screen the Apple TV shows when nobody has chosen a song for about five minutes.
// It is a plain dark screen with the iHymns name that drifts very slowly (so no spot of the TV stays
// lit), or sits still if Reduce Motion is on. Any button wakes it. It never shows a song name.
//
// DETAILED: #2342 (I1, D-043 choice 9). PLACEHOLDER STYLING: the final artwork waits for the brand
// redesign (#2298), so this is neutral (palette black, accent wordmark, text styles only). Reduce
// Motion = a still picture; otherwise a very slow drift, which also protects older TVs from burn-in.
// No song, user or church data goes in: the view takes no such input. VoiceOver reads one sentence.
import IHDesign
import SwiftUI

struct TVIdleView: View {
    let onWake: () -> Void

    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @State private var drifted = false

    var body: some View {
        ZStack {
            IHProjectionPalette.palette(for: .standard).background.color.ignoresSafeArea()
            Text("iHymns")
                .font(.largeTitle.bold())
                .foregroundStyle(IHColorTokens.accent.opacity(0.6))
                .offset(x: drifted ? 140 : -140, y: drifted ? 70 : -70)
        }
        .transition(reduceMotion ? .identity : .opacity)
        .onAppear {
            guard !reduceMotion else { return }
            withAnimation(.easeInOut(duration: 90).repeatForever(autoreverses: true)) { drifted = true }
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("iHymns is resting. Press any button to continue.")
        #if os(tvOS)
        .focusable()
        .onTapGesture(perform: onWake)
        .onMoveCommand { _ in onWake() }
        .onPlayPauseCommand(perform: onWake)
        .onExitCommand(perform: onWake)
        #endif
    }
}
