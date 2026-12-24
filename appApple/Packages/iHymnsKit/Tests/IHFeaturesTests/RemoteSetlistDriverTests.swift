// RemoteSetlistDriverTests.swift
// IHFeaturesTests
//
// ELI5: Checks "play this set list on the TV": places are positions (the same song twice is two
// places), next and previous move by place, the next song is warmed up, and a song the TV may not
// show is skipped only after asking. (#2346, rule #51)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@MainActor
private final class FakeLink: SetlistShowing {
    var outcomes: [SetlistShowOutcome] = []
    private(set) var shown: [SongID] = []
    private(set) var confirmations: [Bool] = []
    private(set) var prepared: [SongID] = []

    func show(_ songId: SongID, confirmedReplace: Bool) async -> SetlistShowOutcome {
        shown.append(songId)
        confirmations.append(confirmedReplace)
        return outcomes.isEmpty ? .shown : outcomes.removeFirst()
    }
    func prepare(_ songId: SongID) { prepared.append(songId) }
}

@MainActor
@Suite("RemoteSetlistDriver (#2346)")
struct RemoteSetlistDriverTests {
    private func id(_ n: Int) -> SongID { SongID(songbookAbbreviation: "MP", number: n) }

    @Test("start shows the first place and warms up the second")
    func startShowsFirst() async {
        let link = FakeLink()
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "Sunday", songs: [id(1), id(2), id(3)])
        #expect(driver.current == 0)
        #expect(link.shown == [id(1)])
        #expect(link.prepared == [id(2)])
    }

    @Test("next and previous move by place and stop at the ends")
    func nextPrevious() async {
        let link = FakeLink()
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [id(1), id(2)])
        await driver.nextSong()
        #expect(driver.current == 1 && !driver.hasNext)
        await driver.nextSong()
        #expect(driver.current == 1)
        await driver.previousSong()
        #expect(driver.current == 0 && !driver.hasPrevious)
        #expect(link.shown == [id(1), id(2), id(1)])
    }

    @Test("the same song twice is two places: moving by place never jumps to the first copy")
    func sameSongTwice() async {
        let link = FakeLink()
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [id(5), id(9), id(5)])
        await driver.nextSong()
        await driver.nextSong()
        #expect(driver.current == 2)
        await driver.previousSong()
        #expect(driver.current == 1)
        #expect(driver.nextSlot == 2)
    }

    @Test("a song the TV may not show asks first; skipping carries on the same way")
    func skipOnlyAfterAsking() async {
        let link = FakeLink()
        link.outcomes = [.shown, .notAvailable, .shown]
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [id(1), id(2), id(3)])
        await driver.nextSong()
        #expect(driver.question == .skip(slot: 1))
        #expect(driver.current == 0)
        #expect(link.shown == [id(1), id(2)])
        await driver.skipUnavailable()
        #expect(driver.question == nil)
        #expect(driver.current == 2)
        #expect(link.shown == [id(1), id(2), id(3)])
    }

    @Test("staying on a refused song sends nothing more")
    func stayDoesNotSend() async {
        let link = FakeLink()
        link.outcomes = [.shown, .notAvailable]
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [id(1), id(2)])
        await driver.nextSong()
        driver.dismissQuestion()
        #expect(link.shown.count == 2)
        #expect(driver.current == 0)
    }

    @Test("replacing is asked first and the yes covers only that one send")
    func replaceAsksOnce() async {
        let link = FakeLink()
        link.outcomes = [.confirmReplace, .shown, .shown]
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [id(1), id(2)])
        #expect(driver.question == .replace(slot: 0))
        #expect(driver.current == nil)
        await driver.confirmReplace()
        #expect(driver.current == 0)
        await driver.nextSong()
        #expect(link.confirmations == [false, true, false])
    }

    @Test("an unreachable TV is a problem, not a skip, and nothing advances")
    func unreachable() async {
        let link = FakeLink()
        link.outcomes = [.unreachable]
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [id(1)])
        #expect(driver.question == .problem(slot: 0))
        #expect(driver.current == nil)
    }

    @Test("an empty set list does nothing")
    func empty() async {
        let link = FakeLink()
        let driver = RemoteSetlistDriver(link: link)
        await driver.start(name: "S", songs: [])
        #expect(!driver.isActive && link.shown.isEmpty)
    }
}
