// TVAccessibility.swift
// IHFeatures
//
// ELI5: The shared helpers that make the Apple TV screens work with VoiceOver, high contrast and larger
// text. They say the SECTION out loud when it changes ("Verse 2, section 3 of 5") instead of reading the
// whole verse over the singing; the words are read only when someone asks ("Read Words"). They also hold
// the "Larger Text" step (1x, 1.25x, 1.5x ... then back round to normal) and the hand-set High Contrast.
//
// DETAILED: X1 (#2349). Pure rules live in `TVAccessibilityRules` so Swift tests can check them without a
// screen. The ONE text-size value is `ProjectionViewModel.textScale` (T0, #2332): "Larger Text" calls
// `setAppearance(theme:textScale:)`, exactly like the phone remote, and keeps no second copy. High contrast
// follows the system's Increase Contrast setting (`ProjectionCanvasView` already reads it) and can ALSO be
// set by hand: `colorSchemeContrast` cannot be written to, so the hand-set choice is passed as the canvas's
// `ProjectionStyle.colourSet` instead. Announcements go through `AccessibilityNotification.Announcement`.
// Nothing here is sent anywhere: words are only spoken locally, and only the section, never lyrics, is announced.
import IHDesign
import IHLive
import IHModels
import SwiftUI

enum TVAccessibilityRules {
    /// The sizes "Larger Text" steps through. After the last one it goes back to normal (1.0).
    static let textScaleLadder: [Double] = [1.0, 1.25, 1.5, 1.75, 2.0, 2.5]

    /// The next size up from `current` (which may be any value the phone set), or 1.0 once at the top.
    static func nextLargerTextScale(current: Double) -> Double {
        textScaleLadder.first(where: { $0 > current + 0.001 }) ?? 1.0
    }

    /// What is said after the size changes: "Text size normal", "Text size 125 percent".
    static func textSizeSpoken(_ scale: Double) -> String {
        abs(scale - 1.0) < 0.001 ? "Text size normal" : "Text size \(Int((scale * 100).rounded())) percent"
    }

    /// The strip is on screen whenever VoiceOver is on, because a VoiceOver user cannot find a hidden one.
    static func stripIsShown(requested: Bool, voiceOverRunning: Bool) -> Bool {
        requested || voiceOverRunning
    }

    /// The projection style: the TV look, with the high-contrast colours when set by hand.
    /// (The system's Increase Contrast is read by the canvas itself and also gives high contrast.)
    static func projectionStyle(handSetHighContrast: Bool, backdrop: ProjectionBackdrop = .default) -> ProjectionStyle {
        var style = ProjectionStyle.tv
        style.backdrop = backdrop
        if handSetHighContrast { style.colourSet = .highContrast }
        return style
    }

    /// "Verse 2", "Chorus", "Chorus 2".
    static func sectionName(type: String, number: Int) -> String {
        let name = type.prefix(1).uppercased() + type.dropFirst()
        let showsNumber = number > 0 && (type.lowercased() == "verse" || number > 1)
        return showsNumber ? "\(name) \(number)" : (name.isEmpty ? "Section" : name)
    }

    /// "Verse 2, section 3 of 5". Never contains a word of the lyrics.
    static func sectionLabel(song: SongDetail?, componentIndex: Int?) -> String? {
        guard let song, let componentIndex else { return nil }
        let parts = song.orderedComponents
        guard parts.indices.contains(componentIndex) else { return nil }
        let part = parts[componentIndex]
        return "\(sectionName(type: part.type, number: part.number)), section \(componentIndex + 1) of \(parts.count)"
    }

    /// The whole screen as one sentence for VoiceOver: what is showing, never the words.
    static func screenLabel(state: IHRPDisplayState, song: SongDetail?, componentIndex: Int?) -> String {
        switch state {
        case .blackout: return "Screen is blank"
        case .logo: return "iHymns logo is showing"
        case .lyrics, .frozen:
            guard let song else { return "No song selected" }
            let frozen = state == .frozen ? " Frozen." : ""
            guard let section = sectionLabel(song: song, componentIndex: componentIndex) else { return "\(song.title).\(frozen)" }
            return "\(song.title). \(section).\(frozen)"
        }
    }

    /// The words of the current section, for "Read Words". `nil` when there is nothing to read.
    static func wordsToRead(song: SongDetail?, componentIndex: Int?, lineIndex: Int?) -> String? {
        guard let song, let componentIndex, song.orderedComponents.indices.contains(componentIndex) else { return nil }
        let lines = song.orderedComponents[componentIndex].lines
        if let lineIndex, lines.indices.contains(lineIndex) { return lines[lineIndex] }
        let text = lines.joined(separator: ". ")
        return text.isEmpty ? nil : text
    }
}

enum TVAccessibilitySettings {
    /// Hand-set High Contrast, stored on this TV only.
    static let highContrastKey = "app.ihymns.tv.highContrast"
}

/// Says the section (never the verse) on every move, labels the picture as one sentence, and offers
/// "Read the words" as an action. Used by BOTH TV screens that draw the projection canvas.
struct TVProjectionAccessibility: ViewModifier {
    let viewModel: ProjectionViewModel
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning

    private var content: (song: SongDetail?, position: ProjectionPosition) { viewModel.renderedContent }

    private var label: String {
        TVAccessibilityRules.screenLabel(
            state: viewModel.displayState, song: content.song, componentIndex: content.position.componentIndex
        )
    }

    func body(content view: Content) -> some View {
        view
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(label)
            .accessibilityHint("The words are not read automatically. Use the Read the words action, or the Read Words button.")
            .accessibilityAddTraits(.updatesFrequently)
            .accessibilityAction(named: "Read the words") { TVProjectionAnnouncer.readWords(viewModel) }
            // A move says the section only. The first line of the song is never read over the singing.
            .onChange(of: viewModel.position) { announceSection() }
            .onChange(of: viewModel.song?.songId) { announceSection() }
            .onChange(of: viewModel.displayState) {
                if voiceOverRunning { AccessibilityNotification.Announcement(label).post() }
            }
    }

    private func announceSection() {
        guard voiceOverRunning else { return }
        let shown = content
        guard let section = TVAccessibilityRules.sectionLabel(song: shown.song, componentIndex: shown.position.componentIndex) else { return }
        AccessibilityNotification.Announcement(section).post()
    }
}

extension View {
    /// X1 (#2349): VoiceOver reading and announcements for a TV screen that shows the projection canvas.
    func tvProjectionAccessibility(_ viewModel: ProjectionViewModel) -> some View {
        modifier(TVProjectionAccessibility(viewModel: viewModel))
    }
}

enum TVProjectionAnnouncer {
    /// Reads the words of the current section, on request only.
    @MainActor static func readWords(_ viewModel: ProjectionViewModel) {
        let shown = viewModel.renderedContent
        let text = TVAccessibilityRules.wordsToRead(
            song: shown.song, componentIndex: shown.position.componentIndex, lineIndex: shown.position.lineIndex
        ) ?? "There are no words to read."
        AccessibilityNotification.Announcement(text).post()
    }

    /// "Larger Text": one step up, back to normal after the biggest. The one text-size value is `textScale`.
    @MainActor static func stepLargerText(_ viewModel: ProjectionViewModel) {
        let next = TVAccessibilityRules.nextLargerTextScale(current: viewModel.textScale)
        viewModel.setAppearance(theme: nil, textScale: next)
        AccessibilityNotification.Announcement(TVAccessibilityRules.textSizeSpoken(next)).post()
    }
}

/// The accessibility buttons both TV strips share: Larger Text, High Contrast, and (VoiceOver only) Read Words.
struct TVAccessibilityControls: View {
    let viewModel: ProjectionViewModel
    @AppStorage(TVAccessibilitySettings.highContrastKey) private var highContrast = false
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning

    var body: some View {
        HStack(spacing: 20) {
            Button("Larger Text") { TVProjectionAnnouncer.stepLargerText(viewModel) }
                .accessibilityValue(TVAccessibilityRules.textSizeSpoken(viewModel.textScale))
                .accessibilityHint("Makes the words bigger. After the biggest size it goes back to normal.")
            Button(highContrast ? "High Contrast: On" : "High Contrast: Off") { highContrast.toggle() }
                .accessibilityHint("Uses stronger colours. This also follows the Increase Contrast setting.")
            if voiceOverRunning {
                Button("Read Words") { TVProjectionAnnouncer.readWords(viewModel) }
            }
        }
    }
}

/// The same hand-set High Contrast as a Settings row, so it can be set away from the Project screen.
struct TVHighContrastToggleRow: View {
    @AppStorage(TVAccessibilitySettings.highContrastKey) private var highContrast = false

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            Toggle("High contrast lyrics", isOn: $highContrast)
            Text("Stronger colours on the projected words. This is always on when Increase Contrast is on in the TV's settings.")
                .font(.footnote).foregroundStyle(.secondary)
        }
    }
}
