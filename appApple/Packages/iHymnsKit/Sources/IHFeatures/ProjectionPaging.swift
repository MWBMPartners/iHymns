// ProjectionPaging.swift
// IHFeatures
//
// ELI5: Works out how big the words can be, and whether a very long verse must be split over several
// "pages" on the TV. First it shrinks the words a little; only if they still do not fit does it split.
// It never drops a line and never shows one twice.
//
// DETAILED (#2337, plan L1): PURE and total (no views, no state). Heights are estimated from the
// text length, because the real layout is only known when drawn: `charsPerRow` from width / (font *
// 0.5), row height = font * 1.25 (a generous estimate, so an error leaves spare room, not cut-off
// words). A single line taller than a whole page gets a page of its own and is allowed to shrink at
// draw time; words are never cut. Pages stay inside the TV's section: the section number sent to a
// phone or a service does not change (see `ProjectionSceneView`).
import Foundation

public enum ProjectionPaging {

    public struct Plan: Sendable, Equatable {
        /// Fraction of the full text size to draw at (`minimumScale ... 1`).
        public let scale: CGFloat
        /// Consecutive, non-overlapping ranges that together cover `0..<lines.count` exactly once.
        public let pages: [Range<Int>]
    }

    /// Rows a line needs at `charsPerRow` characters across (at least 1; an empty line still takes a row).
    static func rows(for line: String, charsPerRow: Int) -> Int {
        let perRow = max(charsPerRow, 1)
        return max(1, (line.count + perRow - 1) / perRow)
    }

    /// Split `weights` (rows per line) into consecutive pages of at most `budget` rows. A line heavier
    /// than `budget` sits alone on its page. Every index appears in exactly one page.
    static func pages(weights: [Int], budget: Int) -> [Range<Int>] {
        guard !weights.isEmpty else { return [] }
        let limit = max(budget, 1)
        var result: [Range<Int>] = []
        var start = 0
        var used = 0
        for (i, w) in weights.enumerated() {
            if used > 0 && used + w > limit {
                result.append(start..<i)
                start = i
                used = 0
            }
            used += w
        }
        result.append(start..<weights.count)
        return result
    }

    /// Choose the text scale and pages for `lines` in an area of `width` x `height` points.
    /// - Parameters:
    ///   - baseFont: the full-size font size in points.
    ///   - extraHeight: height used by things other than lines (the section label), in points.
    public static func plan(
        lines: [String], width: CGFloat, height: CGFloat, baseFont: CGFloat,
        minimumScale: CGFloat, allowsPaging: Bool, extraHeight: CGFloat = 0
    ) -> Plan {
        guard !lines.isEmpty else { return Plan(scale: 1, pages: []) }
        let floorScale = min(max(minimumScale, 0.1), 1)
        let usableHeight = max(height - extraHeight, 1)

        func fits(_ scale: CGFloat) -> (fits: Bool, weights: [Int], budget: Int) {
            let font = max(baseFont * scale, 1)
            let perRow = Int((width / (font * 0.5)).rounded(.down))
            let budget = max(Int((usableHeight / (font * 1.25)).rounded(.down)), 1)
            let weights = lines.map { rows(for: $0, charsPerRow: perRow) }
            return (weights.reduce(0, +) <= budget, weights, budget)
        }

        // Shrink in steps from full size down to the floor; the first that fits wins.
        var scale: CGFloat = 1
        let step: CGFloat = 0.05
        while scale >= floorScale - 0.0001 {
            let attempt = fits(scale)
            if attempt.fits { return Plan(scale: scale, pages: [0..<lines.count]) }
            scale -= step
        }
        let atFloor = fits(floorScale)
        guard allowsPaging else { return Plan(scale: floorScale, pages: [0..<lines.count]) }
        return Plan(scale: floorScale, pages: pages(weights: atFloor.weights, budget: atFloor.budget))
    }

    /// The page containing `line` (clamped), for the karaoke highlight.
    public static func pageIndex(containing line: Int, in pages: [Range<Int>]) -> Int {
        pages.firstIndex(where: { $0.contains(line) }) ?? max(pages.count - 1, 0)
    }
}
