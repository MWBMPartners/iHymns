// IHOpeningView.swift
// iHymns — IHDesign
//
// Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: the animated opening. A burgundy cover shows the hymn board; the "i" card slides in from the
// left, the "H" card from the right, the name fades in, then the board dips and lifts away with the
// cover, and the app is there underneath. Tap, press Select/Play-Pause, or press Esc to skip it.
//
// DETAILED: D-050, D-051, D-056, D-057 (issues #2298, #2275). ONE view for iPhone, iPad, Vision, Mac
// (a short overlay inside the window) and Apple TV; the Apple Watch gets a very short still with a fade.
// Everything is drawn from the shapes in `IHOpeningArtwork` (no SVG is read while the app runs).
//   * Total 2.5 s at most; the app's first screen is already there underneath, so nothing is delayed.
//   * Plays once per launch (`IHOpeningGate`); never in the background; nothing when the person turned
//     "Show opening" off in Settings.
//   * Reduce Motion: a still picture that holds and then fades. No sliding, dipping or lifting.
//   * VoiceOver running: the opening is skipped entirely (`IHOpeningGate`).
//   * Decorative: hidden from VoiceOver, never traps focus, and every platform can skip it.
//   * Sound: only when "Opening sound" is on (off by default); see `IHOpeningSound`.
import SwiftUI

public extension View {
    /// Plays the opening over this view once per launch, when the person has it switched on.
    func ihOpening() -> some View {
        modifier(IHOpeningModifier())
    }
}

/// One playing of the opening.
struct IHOpeningRun: Equatable {
    let start: Date
    let mode: IHOpeningMode
}

struct IHOpeningModifier: ViewModifier {
    @AppStorage(IHOpeningSettings.showKey) private var showOpening = IHOpeningSettings.showDefault
    @AppStorage(IHOpeningSettings.soundKey) private var soundOn = IHOpeningSettings.soundDefault
    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @Environment(\.scenePhase) private var scenePhase
    @State private var run: IHOpeningRun?
    @State private var sound = IHOpeningSound()

    func body(content: Content) -> some View {
        content
            .overlay {
                if let run {
                    IHOpeningView(run: run, onSkip: finish)
                }
            }
            .task { await begin() }
    }

    private var isWatch: Bool {
        #if os(watchOS)
        true
        #else
        false
        #endif
    }

    private func begin() async {
        guard run == nil else { return }
        // `.inactive` is normal while a foreground launch settles; only `.background` means "no screen".
        guard IHOpeningGate.shared.claim(
            isEnabled: showOpening, isInForeground: scenePhase != .background,
            isVoiceOverRunning: IHOpeningAccessibility.isVoiceOverRunning
        ) else { return }
        let mode = IHOpeningMode.choose(reduceMotion: reduceMotion, isWatch: isWatch)
        run = IHOpeningRun(start: Date(), mode: mode)
        if soundOn && !isWatch { sound.play() }
        try? await Task.sleep(for: .seconds(mode.duration))
        finish()
    }

    private func finish() {
        sound.stop()
        run = nil
    }
}

/// The picture itself, with the skip controls.
struct IHOpeningView: View {
    let run: IHOpeningRun
    let onSkip: () -> Void
    #if os(macOS) || os(tvOS)
    @FocusState private var hasFocus: Bool
    #endif

    var body: some View {
        TimelineView(.animation) { timeline in
            let elapsed = timeline.date.timeIntervalSince(run.start)
            Canvas { context, size in
                IHOpeningDrawing.draw(into: context, size: size, elapsed: elapsed, mode: run.mode)
            }
        }
        .ignoresSafeArea()
        .contentShape(Rectangle())
        .onTapGesture { onSkip() }
        #if os(macOS) || os(tvOS)
        .focusable()
        .focusEffectDisabled()
        .focused($hasFocus)
        .onAppear { hasFocus = true }
        .onExitCommand { onSkip() }
        #endif
        #if os(tvOS)
        .onPlayPauseCommand { onSkip() }
        #endif
        // Decorative: VoiceOver skips it and reads the app underneath.
        .accessibilityHidden(true)
    }
}

/// Draws one frame. Colours are the named brand colours in this package's asset catalogue.
enum IHOpeningDrawing {
    static func draw(into context: GraphicsContext, size: CGSize, elapsed: Double, mode: IHOpeningMode) {
        guard size.width > 0, size.height > 0 else { return }
        let unit = min(size.width, size.height) / 400
        let halfW = size.width / 2 / unit
        let halfH = size.height / 2 / unit
        let frame = IHOpeningTimeline.frame(elapsed: elapsed, mode: mode, liftUnits: size.height / unit + 20)

        let burgundy = Color("BrandBurgundy", bundle: .module)
        let deep = Color("BrandBurgundyDeep", bundle: .module)
        let cream = Color("BrandCream", bundle: .module)
        let ledge = Color("BrandLedge", bundle: .module)
        let rose = Color("BrandNameRose", bundle: .module)

        var root = context
        root.translateBy(x: size.width / 2, y: size.height / 2)
        root.scaleBy(x: unit, y: unit)
        root.opacity = frame.wholeOpacity
        root.drawLayer { layer in
            layer.translateBy(x: 0, y: frame.liftY)
            // The cover: exact brand burgundy (D-057). It reaches 10 units below the screen so the dip never shows a gap.
            layer.fill(
                Path(CGRect(x: -halfW - 5, y: -halfH - 1200, width: halfW * 2 + 10, height: halfH * 2 + 1200 + 10)),
                with: .color(burgundy)
            )
            layer.drawLayer { content in
                content.opacity = frame.contentOpacity
                content.drawLayer { board in
                    board.opacity = frame.boardOpacity
                    board.translateBy(x: 0, y: -35.4)
                    board.scaleBy(x: 1.1, y: 1.1)
                    // The board has a thin cream rim so it stays visible on the same-colour cover.
                    board.fill(IHOpeningArtwork.board, with: .color(burgundy))
                    board.stroke(
                        IHOpeningArtwork.board, with: .color(cream),
                        style: StrokeStyle(lineWidth: 2.4, lineJoin: .round)
                    )
                    board.fill(Path(roundedRect: CGRect(x: -50, y: -53, width: 100, height: 2.6), cornerRadius: 1.3), with: .color(deep))
                    board.fill(Path(roundedRect: CGRect(x: -50, y: 59, width: 100, height: 2.6), cornerRadius: 1.3), with: .color(deep))
                    board.fill(IHOpeningArtwork.slot, with: .color(deep))
                    board.fill(Path(CGRect(x: -52, y: 38, width: 104, height: 10)), with: .color(ledge))
                    card(board, opacity: frame.iOpacity, offset: frame.iOffsetX, shape: IHOpeningArtwork.iCard,
                         letter: IHOpeningArtwork.iLetter, letterOrigin: CGPoint(x: -33.88, y: 25),
                         cream: cream, ink: burgundy)
                    card(board, opacity: frame.hOpacity, offset: frame.hOffsetX, shape: IHOpeningArtwork.hCard,
                         letter: IHOpeningArtwork.hLetter, letterOrigin: CGPoint(x: 6.86, y: 25),
                         cream: cream, ink: burgundy)
                }
                content.drawLayer { name in
                    name.opacity = frame.nameOpacity
                    name.translateBy(x: -101.77, y: 105)
                    name.scaleBy(x: 0.38, y: 0.38)
                    name.fill(IHOpeningArtwork.name, with: .color(rose))
                }
            }
        }
    }

    private static func card(
        _ context: GraphicsContext, opacity: Double, offset: Double, shape: Path, letter: Path,
        letterOrigin: CGPoint, cream: Color, ink: Color
    ) {
        context.drawLayer { layer in
            layer.opacity = opacity
            layer.translateBy(x: offset, y: 0)
            layer.fill(shape, with: .color(cream))
            layer.translateBy(x: letterOrigin.x, y: letterOrigin.y)
            layer.scaleBy(x: 0.34, y: 0.34)
            layer.fill(letter, with: .color(ink))
        }
    }
}

/// The two Settings switches, shared by every platform's Settings screen.
///
/// ELI5: "Show opening" and "Opening sound" (the Watch has no sound).
public struct IHOpeningSettingsRows: View {
    @AppStorage(IHOpeningSettings.showKey) private var showOpening = IHOpeningSettings.showDefault
    @AppStorage(IHOpeningSettings.soundKey) private var openingSound = IHOpeningSettings.soundDefault
    private let showsSound: Bool

    public init(showsSound: Bool = true) {
        self.showsSound = showsSound
    }

    public var body: some View {
        Toggle("Show opening", isOn: $showOpening)
        if showsSound {
            Toggle("Opening sound", isOn: $openingSound)
                .disabled(!showOpening)
        }
    }
}
