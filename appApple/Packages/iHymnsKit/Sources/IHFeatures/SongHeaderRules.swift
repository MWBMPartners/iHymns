// SongHeaderRules.swift
// IHFeatures
//
// ELI5: The small rules behind the top of a song page: what the one line under the title says, and
// when the title is allowed to appear in the bar at the top of the screen.
//
// DETAILED: D-079 (#2380): the title is drawn ONCE, in full, in the page. The bar at the top shows it
// only after the person has scrolled the page's own title out of sight; before that the bar stays
// empty, so the same words are never on screen twice (and never cut short with "..."). The rules are
// pure functions so they can be tested without any screen.
import Foundation
import SwiftUI

enum SongHeaderRules {
    /// How far (in points) the page must have scrolled before its own title has left the screen and
    /// the bar may show it instead. About one large-title line plus its spacing.
    static let titleLeavesAfter: Double = 56

    /// True when the bar at the top should show the song's title.
    static func barShowsTitle(scrollOffset: Double) -> Bool {
        scrollOffset > titleLeavesAfter
    }

    /// The one line under the title: number, songbook, then the writers, skipping anything missing.
    static func detailLine(number: Int?, songbook: String, writers: [String]) -> String {
        var parts: [String] = []
        if let number { parts.append("#\(number)") }
        let book = songbook.trimmingCharacters(in: .whitespaces)
        if !book.isEmpty { parts.append(book) }
        let names = writers.map { $0.trimmingCharacters(in: .whitespaces) }.filter { !$0.isEmpty }
        if !names.isEmpty { parts.append(names.joined(separator: ", ")) }
        return parts.joined(separator: " · ")
    }
}

extension View {
    /// Reports how far this scroll view has scrolled, so the top bar knows when to show the title.
    func trackTitleScroll(_ offset: Binding<Double>) -> some View {
        onScrollGeometryChange(for: Double.self) { geometry in
            Double(geometry.contentOffset.y + geometry.contentInsets.top)
        } action: { _, new in
            offset.wrappedValue = new
        }
    }
}
