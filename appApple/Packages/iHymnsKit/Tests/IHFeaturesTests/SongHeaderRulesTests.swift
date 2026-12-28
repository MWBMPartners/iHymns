import Testing
@testable import IHFeatures

@Suite("SongHeaderRules")
struct SongHeaderRulesTests {
    @Test("The bar stays empty until the page's own title has scrolled away")
    func barTitleOnlyAfterScroll() {
        #expect(!SongHeaderRules.barShowsTitle(scrollOffset: 0))
        #expect(!SongHeaderRules.barShowsTitle(scrollOffset: SongHeaderRules.titleLeavesAfter))
        #expect(SongHeaderRules.barShowsTitle(scrollOffset: SongHeaderRules.titleLeavesAfter + 1))
    }

    @Test("The detail line holds number, songbook and writers, and skips what is missing")
    func detailLine() {
        #expect(SongHeaderRules.detailLine(number: 12, songbook: "Mission Praise", writers: ["John Newton"]) == "#12 · Mission Praise · John Newton")
        #expect(SongHeaderRules.detailLine(number: nil, songbook: "Mission Praise", writers: []) == "Mission Praise")
        #expect(SongHeaderRules.detailLine(number: 3, songbook: " ", writers: ["A", " ", "B"]) == "#3 · A, B")
        #expect(SongHeaderRules.detailLine(number: nil, songbook: "", writers: []) == "")
    }
}
