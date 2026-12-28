// ReadingChromeRules.swift
// IHFeatures
//
// ELI5: When the song buttons at the bottom should slide out of the way. They hide while you scroll
// down through the words and come back when you scroll up, reach the top, or tap the words. They
// never hide for someone using VoiceOver, and a switch in Settings turns the hiding off.
//
// DETAILED: D-094 (#2382 decision 16). Pure functions, so the behaviour is tested without a screen.
// The setting is device-only (`IHReadingKeys.fadeButtons`, on by default).
import Foundation
import IHDesign
import SwiftUI

enum ReadingChromeRules {
    /// Near the top the buttons always stay.
    static let hideBelow: Double = 80
    /// Smaller movements than this (a finger resting, a bounce) change nothing.
    static let minimumMove: Double = 12

    /// Whether the buttons should be hidden after the words scrolled from `previousOffset` to `newOffset`.
    static func nextHidden(current: Bool, previousOffset: Double, newOffset: Double, enabled: Bool, voiceOverRunning: Bool) -> Bool {
        guard enabled, !voiceOverRunning else { return false }
        guard newOffset > hideBelow else { return false }
        let move = newOffset - previousOffset
        if move > minimumMove { return true }
        if move < -minimumMove { return false }
        return current
    }

    /// The hidden state must be cleared when the person turns the switch off or VoiceOver starts.
    static func visibleNow(enabled: Bool, voiceOverRunning: Bool, hidden: Bool) -> Bool {
        !hidden || !enabled || voiceOverRunning
    }
}

extension View {
    /// Reports how far the words have scrolled (so the top bar knows when to show the title, D-079) and
    /// hides or shows the bottom buttons (D-094). Tapping the words brings the buttons back.
    func trackReading(offset: Binding<Double>, buttonsHidden: Binding<Bool>) -> some View {
        modifier(ReadingScrollTracker(offset: offset, buttonsHidden: buttonsHidden))
    }
}

private struct ReadingScrollTracker: ViewModifier {
    @Binding var offset: Double
    @Binding var buttonsHidden: Bool
    @AppStorage(IHReadingKeys.fadeButtons) private var fadeEnabled = true
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    private func set(_ hidden: Bool) {
        guard hidden != buttonsHidden else { return }
        withAnimation(reduceMotion ? nil : .easeInOut(duration: 0.2)) { buttonsHidden = hidden }
    }

    func body(content: Content) -> some View {
        content
            .onScrollGeometryChange(for: Double.self) { geometry in
                Double(geometry.contentOffset.y + geometry.contentInsets.top)
            } action: { old, new in
                offset = new
                set(ReadingChromeRules.nextHidden(
                    current: buttonsHidden, previousOffset: old, newOffset: new,
                    enabled: fadeEnabled, voiceOverRunning: voiceOverRunning
                ))
            }
            .onChange(of: fadeEnabled) { _, _ in
                if ReadingChromeRules.visibleNow(enabled: fadeEnabled, voiceOverRunning: voiceOverRunning, hidden: buttonsHidden) { set(false) }
            }
            .onChange(of: voiceOverRunning) { _, _ in
                if ReadingChromeRules.visibleNow(enabled: fadeEnabled, voiceOverRunning: voiceOverRunning, hidden: buttonsHidden) { set(false) }
            }
            .simultaneousGesture(TapGesture().onEnded { set(false) })
    }
}
