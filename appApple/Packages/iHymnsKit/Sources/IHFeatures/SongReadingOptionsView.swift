// SongReadingOptionsView.swift
// IHFeatures
//
// ELI5: The "Aa" panel. One button on a song opens it, and it holds everything about how the words
// look: how big, which letter style, how much space between lines, and whether chords show. The same
// two pickers (letter style, line spacing) are used in Settings, so the choice is made the same way
// everywhere. Pinching the words also changes the size.
//
// DETAILED: D-078 (one "Aa" panel plus pinch), D-077 (Plain / Book / Dyslexia-Friendly), D-027 (the
// words follow the phone's own text size; the size here is the person's own scale ON TOP of it) and
// #2380. The numbers and the clamping live in `IHReadingSize` (IHDesign, tested). Text size, chords and
// the Dyslexia-Friendly choice are registry settings that follow the person's account; the Book style
// and the line spacing are device-only, and the panel says so in words.
import IHDesign
import SwiftUI

/// Letter style choice, bound straight to the stored flags (shared by the Aa panel and Settings).
struct ReadingStylePicker: View {
    @AppStorage(IHReadingKeys.dyslexia) private var dyslexia = false
    @AppStorage(IHReadingKeys.bookStyle) private var book = false

    private var choice: Binding<IHReadingStyleChoice> {
        Binding(
            get: { IHReadingStyleChoice(dyslexia: dyslexia, book: book) },
            set: { new in
                let flags = new.flags
                dyslexia = flags.dyslexia
                book = flags.book
            }
        )
    }

    var body: some View {
        Picker("Letter Style", selection: choice) {
            ForEach(IHReadingStyleChoice.allCases) { Text($0.title).tag($0) }
        }
    }
}

/// Line spacing choice (device-only).
struct ReadingLineSpacingPicker: View {
    @AppStorage(IHReadingKeys.lineSpacing) private var word = IHLineSpacing.standard.rawValue

    var body: some View {
        Picker("Line Spacing", selection: Binding(
            get: { IHLineSpacing(stored: word) },
            set: { word = $0.rawValue }
        )) {
            ForEach(IHLineSpacing.allCases) { Text($0.title).tag($0) }
        }
    }
}

/// The panel behind the "Aa" button.
struct SongReadingOptionsView: View {
    @Binding var textScale: Double
    @Binding var showChords: Bool
    let hasChords: Bool
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            Form {
                Section("Text Size") {
                    HStack {
                        Button {
                            textScale = IHReadingSize.smaller(textScale)
                        } label: { Label("Smaller Text", systemImage: "textformat.size.smaller").labelStyle(.iconOnly) }
                            .disabled(textScale <= IHReadingSize.minScale)
                        #if os(tvOS)
                        Text("\(Int((textScale * 100).rounded()))%").frame(maxWidth: .infinity)
                        #else
                        Slider(value: $textScale, in: IHReadingSize.minScale...IHReadingSize.maxScale, step: IHReadingSize.step)
                            .accessibilityLabel("Text Size")
                            .accessibilityValue("\(Int((textScale * 100).rounded())) percent")
                        #endif
                        Button {
                            textScale = IHReadingSize.bigger(textScale)
                        } label: { Label("Larger Text", systemImage: "textformat.size.larger").labelStyle(.iconOnly) }
                            .disabled(textScale >= IHReadingSize.maxScale)
                    }
                    .buttonStyle(.borderless)
                    if textScale != 1 {
                        Button("Reset to Normal Size") { textScale = 1 }
                    }
                }
                Section {
                    ReadingStylePicker()
                    ReadingLineSpacingPicker()
                    if hasChords {
                        Toggle("Show Chords", isOn: $showChords)
                    }
                } header: {
                    Text("Reading Style")
                } footer: {
                    Text("Size, chords and the Dyslexia-Friendly style follow you to your other devices when you are signed in. The Book style and line spacing are saved on this device only. You can also pinch the words to change their size.")
                }
            }
            .navigationTitle("Text Size and Style")
            #if os(iOS)
            .navigationBarTitleDisplayMode(.inline)
            #endif
            .toolbar {
                ToolbarItem(placement: .confirmationAction) {
                    Button("Done") { dismiss() }
                }
            }
        }
        #if os(iOS)
        .presentationDetents([.medium, .large])
        #endif
    }
}

#if os(iOS) || os(macOS) || os(visionOS)
extension View {
    /// Pinching the words changes their size (D-078). Added alongside the scroll gestures, never over them.
    func pinchToResize(_ textScale: Binding<Double>) -> some View {
        modifier(PinchToResize(textScale: textScale))
    }
}

private struct PinchToResize: ViewModifier {
    @Binding var textScale: Double
    @State private var startScale: Double?

    func body(content: Content) -> some View {
        content.simultaneousGesture(
            MagnifyGesture()
                .onChanged { value in
                    let start = startScale ?? textScale
                    startScale = start
                    textScale = IHReadingSize.pinched(from: start, magnification: value.magnification)
                }
                .onEnded { _ in startScale = nil }
        )
    }
}
#else
extension View {
    func pinchToResize(_ textScale: Binding<Double>) -> some View { self }
}
#endif
