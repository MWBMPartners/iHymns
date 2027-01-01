// NumberEntryModelTests.swift
// IHFeaturesTests
//
// ELI5: Checks the TV number pad's brain: leading zeros, the same number in two books, no book
// chosen, a hidden song, and the remembered book. (#2340)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("NumberEntryModel (#2340)")
struct NumberEntryModelTests {
    private func song(_ abbr: String, _ number: Int?, _ title: String, book: String = "") -> SongSummary {
        let id = SongID(songbookAbbreviation: abbr, number: number ?? 0)
        return SongSummary(songId: id, title: title, songbookAbbreviation: abbr, number: number, songbookName: book)
    }

    /// What this reader may see; a hidden song is simply not in it.
    private var catalogue: [SongSummary] {
        [song("MP", 7, "Seven", book: "Mission Praise"), song("CP", 7, "Also Seven", book: "Carols"),
         song("MP", 237, "Two Three Seven", book: "Mission Praise"), song("MP", nil, "No number", book: "Mission Praise")]
    }

    private func typed(_ text: String, book: String? = nil) -> NumberEntryModel {
        var model = NumberEntryModel(bookAbbreviation: book)
        for ch in text { if let d = ch.wholeNumberValue { model.append(digit: d) } }
        return model
    }

    @Test("nothing typed gives empty")
    func empty() { #expect(NumberEntryModel().result(in: catalogue) == .empty) }

    @Test("leading zeros are ignored")
    func leadingZeros() {
        guard case .matches(let found) = typed("007").result(in: catalogue) else { Issue.record("no match"); return }
        #expect(found.count == 2)
        #expect(typed("007").digits == "007")
    }

    @Test("the same number in two books shows both when no book is chosen, one when it is")
    func repeatedNumbers() {
        guard case .matches(let both) = typed("7").result(in: catalogue) else { Issue.record("no match"); return }
        #expect(Set(both.map(\.songbookAbbreviation)) == ["MP", "CP"])
        guard case .matches(let one) = typed("7", book: "CP").result(in: catalogue) else { Issue.record("no match"); return }
        #expect(one.map(\.title) == ["Also Seven"])
    }

    @Test("a hidden song and a made-up number give the same answer")
    func hiddenSameAsUnknown() {
        let hidden = typed("999").result(in: catalogue)
        let unknown = typed("12345").result(in: catalogue)
        #expect(hidden == .none)
        #expect(unknown == .none)
        #expect(NumberEntryResult.noneMessage == "No song with that number here")
        // A song removed from the catalogue (hidden for this reader) is simply not found.
        let withoutSeven = catalogue.filter { $0.number != 237 }
        #expect(typed("237").result(in: withoutSeven) == .none)
    }

    @Test("digits are capped and delete and clear work")
    func editing() {
        var model = typed("123456789")
        #expect(model.digits.count == NumberEntryModel.maxDigits)
        model.deleteLast()
        #expect(model.digits == "1234")
        model.clear()
        #expect(model.number == nil)
        model.deleteLast() // no crash on empty
    }

    @Test("books list only books with numbered songs, by name")
    func books() {
        #expect(NumberEntryModel.books(in: catalogue).map(\.abbreviation) == ["CP", "MP"])
    }

    @Test("the last book is remembered, and forgotten if no longer visible")
    func memory() throws {
        let defaults = try #require(UserDefaults(suiteName: "NumberEntryModelTests-\(UUID().uuidString)"))
        let memory = NumberEntryMemory(defaults: defaults)
        memory.lastBook = "CP"
        #expect(memory.lastBook(in: catalogue) == "CP")
        #expect(memory.lastBook(in: catalogue.filter { $0.songbookAbbreviation != "CP" }) == nil)
    }

    @Test("Go opens a song only when exactly one matches")
    func goTarget() {
        #expect(typed("237").goTarget(in: catalogue)?.title == "Two Three Seven")
        #expect(typed("7").goTarget(in: catalogue) == nil)
        #expect(typed("7", book: "CP").goTarget(in: catalogue)?.title == "Also Seven")
        #expect(typed("999").goTarget(in: catalogue) == nil)
        #expect(NumberEntryModel().goTarget(in: catalogue) == nil)
    }

    @Test("the TV and the Number screen remember their books separately")
    func separateMemories() throws {
        let defaults = try #require(UserDefaults(suiteName: "NumberEntryModelTests-\(UUID().uuidString)"))
        NumberEntryMemory(defaults: defaults).lastBook = "CP"
        let screen = NumberEntryMemory(defaults: defaults, key: NumberEntryMemory.screenKey)
        #expect(screen.lastBook == nil)
        screen.lastBook = "MP"
        #expect(NumberEntryMemory(defaults: defaults).lastBook == "CP")
    }
}
