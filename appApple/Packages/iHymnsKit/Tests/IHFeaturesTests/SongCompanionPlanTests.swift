// SongCompanionPlanTests.swift
// IHFeaturesTests
//
// ELI5: Checks which "second pages" the reading spread offers, so an empty page is never shown (#2283).
import Testing
@testable import IHFeatures

@Suite("SongCompanionPlan")
struct SongCompanionPlanTests {
    @Test("Nothing to show means no spread")
    func none() {
        #expect(SongCompanionPlan.availableKinds(hasSheetMusic: false, otherLanguageCounterparts: 0, hasDetailsContent: false).isEmpty)
    }

    @Test("Each kind appears only when it has content, in a fixed order")
    func order() {
        #expect(SongCompanionPlan.availableKinds(hasSheetMusic: true, otherLanguageCounterparts: 2, hasDetailsContent: true) == [.sheetMusic, .translation, .details])
        #expect(SongCompanionPlan.availableKinds(hasSheetMusic: false, otherLanguageCounterparts: 1, hasDetailsContent: false) == [.translation])
    }

    @Test("A chosen kind that is missing falls back to the first that exists")
    func fallback() {
        #expect(SongCompanionPlan.resolved(.sheetMusic, in: [.details]) == .details)
        #expect(SongCompanionPlan.resolved(.details, in: [.sheetMusic, .details]) == .details)
        #expect(SongCompanionPlan.resolved(.details, in: []) == nil)
    }
}
