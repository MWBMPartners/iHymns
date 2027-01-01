// NumberKeypad.swift
// IHFeatures
//
// ELI5: The number you have typed, and the keys to type it with. The phone remote and the Number
// screen both use these, so they look and work the same.
//
// DETAILED: #2580 (moved out of `PhoneNumberPadView`, #2346). All the thinking stays in
// `NumberEntryModel`. Keys are at least 56 points high (the minimum is 44) and use the system's text
// styles, so Dynamic Type works. The last key differs between the two screens ("Clear" on the remote,
// "Go" on the Number screen), so the caller supplies it.
import SwiftUI

/// The typed number, large, with what VoiceOver says for it.
struct NumberKeypadDisplay: View {
    let digits: String

    var body: some View {
        Text(digits.isEmpty ? "Type a number" : digits)
            .font(.largeTitle.weight(.bold)).monospacedDigit()
            .frame(maxWidth: .infinity, alignment: .center)
            .accessibilityLabel(digits.isEmpty ? "No number typed" : "Number \(digits)")
    }
}

/// Keys 1 to 9, then delete, 0 and the caller's own key.
struct NumberKeypad<LastKey: View>: View {
    @Binding var model: NumberEntryModel
    /// Also type with a hardware keyboard (digits and Delete). Off where a text field shares the screen.
    var usesKeyboard = false
    @ViewBuilder let lastKey: () -> LastKey
    private let keys: [[Int]] = [[1, 2, 3], [4, 5, 6], [7, 8, 9]]

    var body: some View {
        VStack(spacing: 8) {
            ForEach(keys, id: \.self) { row in
                HStack(spacing: 8) { ForEach(row, id: \.self) { digitKey($0) } }
            }
            HStack(spacing: 8) {
                Button { model.deleteLast() } label: { Image(systemName: "delete.left").numberKeyFrame() }
                    .accessibilityLabel("Delete last digit")
                    .keypadShortcut(usesKeyboard ? "\u{7F}" : nil)
                digitKey(0)
                lastKey()
            }
        }
        .buttonStyle(.bordered)
    }

    private func digitKey(_ digit: Int) -> some View {
        Button { model.append(digit: digit) } label: {
            Text("\(digit)").font(.title2.weight(.semibold)).numberKeyFrame()
        }
        .keypadShortcut(usesKeyboard ? Character("\(digit)") : nil)
    }
}

extension View {
    /// A plain hardware-keyboard key for a button (none on TV and Watch, which have no such thing).
    @ViewBuilder
    func keypadShortcut(_ key: Character?) -> some View {
        #if os(tvOS) || os(watchOS)
        self
        #else
        if let key {
            keyboardShortcut(key == "\u{7F}" ? .delete : KeyEquivalent(key), modifiers: [])
        } else {
            self
        }
        #endif
    }

    /// A key at least 56 points high and as wide as its share, so it is easy to hit.
    func numberKeyFrame() -> some View { frame(maxWidth: .infinity, minHeight: 56) }
}
