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

    /// How far the words can scroll, in the units the tracker uses (the offset plus the top bar's inset).
    /// `containerSize` already leaves out the bars, so the end is simply the content height minus it;
    /// adding the bar insets again made the end too far away and let a bounce count as scrolling (review round 2).
    static func maxOffset(contentHeight: Double, containerHeight: Double) -> Double {
        max(contentHeight - containerHeight, 0)
    }

    /// Follows the words as they scroll and says whether the buttons should be hidden.
    ///
    /// DETAILED (review S2): the distance is added up from the point where the scroll last changed
    /// direction, not measured between two neighbouring reports (a slow, steady scroll moves only a
    /// few points per report and would never pass the minimum). Movement past either end of the words
    /// (the rubber-band bounce) is ignored.
    struct Tracker: Equatable {
        private(set) var hidden = false
        private var last: Double?
        private var anchor: Double = 0
        private var direction: Int = 0

        init(hidden: Bool = false) { self.hidden = hidden }

        /// Takes one scroll report and returns whether the buttons should now be hidden.
        @discardableResult
        mutating func scrolled(to offset: Double, maxOffset: Double, enabled: Bool, voiceOverRunning: Bool) -> Bool {
            guard enabled, !voiceOverRunning else { reset(at: offset); hidden = false; return false }
            if offset < 0 || offset > max(maxOffset, 0) { return hidden }
            guard offset > ReadingChromeRules.hideBelow else { reset(at: offset); hidden = false; return false }
            guard let previous = last else { last = offset; anchor = offset; return hidden }
            let delta = offset - previous
            guard delta != 0 else { return hidden }
            let now = delta > 0 ? 1 : -1
            if now != direction { direction = now; anchor = previous }
            last = offset
            let travel = offset - anchor
            if travel > ReadingChromeRules.minimumMove { hidden = true }
            else if travel < -ReadingChromeRules.minimumMove { hidden = false }
            return hidden
        }

        /// A tap on the words, the switch turning off or VoiceOver starting: show the buttons and start counting afresh.
        mutating func show() { hidden = false; direction = 0; anchor = last ?? 0 }

        private mutating func reset(at offset: Double) { last = offset; anchor = offset; direction = 0 }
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
    @State private var tracker = ReadingChromeRules.Tracker()
    @AppStorage(IHReadingKeys.fadeButtons) private var fadeEnabled = true
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    private func set(_ hidden: Bool) {
        guard hidden != buttonsHidden else { return }
        withAnimation(reduceMotion ? nil : .easeInOut(duration: 0.2)) { buttonsHidden = hidden }
    }

    func body(content: Content) -> some View {
        content
            .onScrollGeometryChange(for: ReadingScrollReport.self) { geometry in
                let top = geometry.contentInsets.top
                let end = ReadingChromeRules.maxOffset(contentHeight: Double(geometry.contentSize.height), containerHeight: Double(geometry.containerSize.height))
                return ReadingScrollReport(offset: Double(geometry.contentOffset.y + top), maxOffset: end)
            } action: { _, new in
                offset = new.offset
                set(tracker.scrolled(to: new.offset, maxOffset: new.maxOffset, enabled: fadeEnabled, voiceOverRunning: voiceOverRunning))
            }
            .onChange(of: fadeEnabled) { _, _ in
                if ReadingChromeRules.visibleNow(enabled: fadeEnabled, voiceOverRunning: voiceOverRunning, hidden: buttonsHidden) { tracker.show(); set(false) }
            }
            .onChange(of: voiceOverRunning) { _, _ in
                if ReadingChromeRules.visibleNow(enabled: fadeEnabled, voiceOverRunning: voiceOverRunning, hidden: buttonsHidden) { tracker.show(); set(false) }
            }
            .simultaneousGesture(TapGesture().onEnded { tracker.show(); set(false) })
    }
}

/// One scroll report: how far the words have moved, and how far they can move.
private struct ReadingScrollReport: Equatable {
    var offset: Double
    var maxOffset: Double
}
