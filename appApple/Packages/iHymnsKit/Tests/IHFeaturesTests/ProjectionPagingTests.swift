// ProjectionPagingTests.swift
// IHFeaturesTests
//
// ELI5: A long verse split over pages must never lose a line or show one twice, whether the verse has
// one line, twelve, or lines so long they wrap many times.
import CoreGraphics
import Testing
@testable import IHFeatures

@Suite("ProjectionPaging (#2337)")
struct ProjectionPagingTests {
    private func covered(_ pages: [Range<Int>]) -> [Int] { pages.flatMap { Array($0) } }

    private func plan(_ lines: [String], height: CGFloat = 900, paging: Bool = true) -> ProjectionPaging.Plan {
        ProjectionPaging.plan(lines: lines, width: 1760, height: height, baseFont: 120, minimumScale: 0.6, allowsPaging: paging)
    }

    @Test("one short line: full size, one page")
    func oneLine() {
        let p = plan(["Amazing grace"])
        #expect(p.scale == 1)
        #expect(p.pages == [0..<1])
    }

    @Test("no lines: no pages")
    func noLines() { #expect(plan([]).pages.isEmpty) }

    @Test("twelve lines: every line exactly once, in order")
    func twelveLines() {
        let lines = (1...12).map { "Line number \($0) of the verse" }
        let p = plan(lines)
        #expect(covered(p.pages) == Array(0..<12))
        #expect(p.pages.count > 1)
        #expect(p.scale >= 0.6 - 0.0001)
    }

    @Test("very long lines never lose or repeat a line, and a huge line sits alone")
    func veryLong() {
        let huge = String(repeating: "word ", count: 400)
        let lines = ["short", huge, "short again", huge, "end"]
        let p = plan(lines)
        #expect(covered(p.pages) == Array(0..<5))
        let hugePages = p.pages.filter { $0.contains(1) || $0.contains(3) }
        #expect(hugePages.allSatisfy { $0.count == 1 })
    }

    @Test("paging off: one page, shrinks to the floor")
    func pagingOff() {
        let lines = (1...30).map { "A fairly long line of words number \($0) in this verse" }
        let p = plan(lines, paging: false)
        #expect(p.pages == [0..<30])
        #expect(p.scale == 0.6)
    }

    @Test("raw splitter covers exactly once for many shapes")
    func splitter() {
        for count in 0...25 {
            for budget in [1, 2, 3, 7, 40] {
                let weights = (0..<count).map { ($0 % 4) + 1 }
                let pages = ProjectionPaging.pages(weights: weights, budget: budget)
                #expect(pages.flatMap { Array($0) } == Array(0..<count))
            }
        }
    }

    @Test("the page holding a line is found")
    func pageContaining() {
        let pages = [0..<3, 3..<5, 5..<9]
        #expect(ProjectionPaging.pageIndex(containing: 4, in: pages) == 1)
        #expect(ProjectionPaging.pageIndex(containing: 99, in: pages) == 2)
    }

    @Test("caption shows book label and public number, never the song id")
    func caption() {
        #expect(ProjectionStyle.captionText(number: 237, songbook: "MP", title: "Abide") == "MP 237 · Abide")
        #expect(ProjectionStyle.captionText(number: nil, songbook: "MP", title: "Abide") == "MP · Abide")
        #expect(ProjectionStyle.captionText(number: nil, songbook: "", title: "Abide") == "Abide")
    }

    @Test("right-to-left languages are detected")
    func rtl() {
        #expect(ProjectionStyle.isRightToLeft(language: "ar"))
        #expect(ProjectionStyle.isRightToLeft(language: "he"))
        #expect(!ProjectionStyle.isRightToLeft(language: "en"))
        #expect(!ProjectionStyle.isRightToLeft(language: ""))
    }

    @Test("styles: TV margin is 80, system contrast wins")
    func styles() {
        #expect(ProjectionStyle.tv.sideMargin == 80)
        #expect(ProjectionStyle.tv.effectiveColourSet(increaseContrast: true) == .highContrast)
        #expect(ProjectionStyle(colourSet: .colourBlindSafe).effectiveColourSet(increaseContrast: false) == .colourBlindSafe)
    }
}
