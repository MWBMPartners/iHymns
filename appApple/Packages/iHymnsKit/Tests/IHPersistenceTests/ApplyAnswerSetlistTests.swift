// ApplyAnswerSetlistTests.swift
// IHPersistenceTests
//
// ELI5: Checks every row of the plan's table for what the device does with the account's answer about a set list.
//
// DETAILED: #2300 step S5 (rule R8). One test per row; each names the change that must turn it red.
import Foundation
import GRDB
import Testing
@testable import IHPersistence
import IHModels

@Suite("Applying account answers to set lists (#2300 S5)")
struct ApplyAnswerSetlistTests {
    private func entry(_ raw: String) throws -> SetlistSongEntry {
        SetlistSongEntry(songId: try #require(SongID(rawValue: raw)), title: raw, songbookAbbreviation: "MP", number: 1)
    }

    /// An open account with one marked list "slist-a" holding two songs; returns what a send would carry.
    private func openWithList(_ store: OfflineStore) async throws -> (AccountOnDevice, SentSetlist) {
        let account = try await store.openAccount(accountId: 7, signInMark: "mark")
        let list = Setlist(id: "slist-a", name: "Sunday", songs: [try entry("MP-1"), try entry("MP-2")])
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in .save(list) }
        let row = try #require(try await store.savedSetlistRows(owner: account.owner).first)
        return (account, SentSetlist(setlist: row.setlist, changeId: row.changeId))
    }

    private func accountCopy(name: String, songs: [SetlistSongEntry], updatedAt: String = "2026-12-26 10:00:00") -> Setlist {
        Setlist(id: "slist-a", name: name, songs: songs, createdAt: "2026-12-01 08:00:00", updatedAt: updatedAt)
    }

    private func rows(_ store: OfflineStore) async throws -> [SavedSetlistRow] { try await store.savedSetlistRows(owner: .account(7)) }

    @Test("saved: the mark clears and the account's own time is kept (red if the outcomes are swapped)")
    func saved() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let answer = SetlistSyncResult(setlists: [accountCopy(name: "Sunday", songs: sent.setlist.songs)], syncedAt: "2026-12-26 10:00:00")
        let result = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: answer)
        #expect(result.status == .applied && result.cleared == 1)
        let row = try #require(try await rows(store).first)
        #expect(!row.isMarked && row.accountUpdatedAt == "2026-12-26 10:00:00" && row.setlist.name == "Sunday")
    }

    @Test("a clash with resolution 'device' is a save (red if it is treated as the account winning)")
    func resolutionDevice() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let answer = SetlistSyncResult(
            setlists: [accountCopy(name: "Sunday", songs: sent.setlist.songs)],
            conflicts: [SetlistSyncConflict(id: "slist-a", reason: "newer_on_server", resolution: "device")]
        )
        _ = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: answer)
        let all = try await rows(store)
        #expect(all.count == 1 && !all[0].isMarked && all[0].setlist.songs.count == 2)
    }

    @Test("resolution 'account': the account's copy is taken and nothing else is created (red if the outcomes are swapped)")
    func resolutionAccount() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let theirs = accountCopy(name: "Sunday (their edit)", songs: [try entry("MP-9")])
        let answer = SetlistSyncResult(setlists: [theirs], conflicts: [SetlistSyncConflict(id: "slist-a", reason: "newer_on_server", resolution: "account")])
        _ = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: answer)
        let all = try await rows(store)
        #expect(all.count == 1)
        #expect(all[0].setlist.name == "Sunday (their edit)" && all[0].setlist.songs.map(\.songId.rawValue) == ["MP-9"] && !all[0].isMarked)
    }

    @Test("a clash with no resolution (older server): account's copy taken, this device's version kept as a new marked list (red if the copy is not made)")
    func clashWithoutResolution() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let theirs = accountCopy(name: "Sunday", songs: [try entry("MP-9")])
        let answer = SetlistSyncResult(setlists: [theirs], conflicts: [SetlistSyncConflict(id: "slist-a", reason: "newer_on_server")])
        let result = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: answer)
        let all = try await rows(store)
        #expect(all.count == 2)
        let original = try #require(all.first { $0.setlist.id == "slist-a" })
        #expect(!original.isMarked && original.setlist.songs.map(\.songId.rawValue) == ["MP-9"])
        let copy = try #require(all.first { $0.setlist.id != "slist-a" })
        #expect(copy.isMarked && copy.setlist.name == "Sunday (from this device)" && copy.setlist.songs.map(\.songId.rawValue) == ["MP-1", "MP-2"])
        #expect(copy.accountUpdatedAt.isEmpty && result.relocatedTo == copy.setlist.id)
    }

    @Test("deleted elsewhere, edited here: the edit stays as a new marked list and the old row goes (red if the old row stays or the edit is lost)")
    func deletedElsewhereEditedHere() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let answer = SetlistSyncResult(setlists: [], tombstones: [SetlistTombstone(id: "slist-a", deletedAt: "2026-12-26 09:00:00", reason: "user")])
        let result = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: answer)
        let all = try await rows(store)
        #expect(all.count == 1 && all[0].setlist.id != "slist-a" && all[0].isMarked)
        #expect(all[0].setlist.name == "Sunday" && all[0].setlist.songs.count == 2 && all[0].accountUpdatedAt.isEmpty)
        #expect(result.relocatedTo == all[0].setlist.id)
    }

    @Test("an edit made while the answer was on its way survives each kind of answer (red if the changeId check is skipped)")
    func editDuringClashSurvives() async throws {
        let answers: [(String, (SetlistSyncResult))] = [
            ("saved", SetlistSyncResult(setlists: [accountCopy(name: "Sunday", songs: [])])),
            ("account", SetlistSyncResult(setlists: [accountCopy(name: "Theirs", songs: [])], conflicts: [SetlistSyncConflict(id: "slist-a", resolution: "account")])),
            ("older", SetlistSyncResult(setlists: [accountCopy(name: "Theirs", songs: [])], conflicts: [SetlistSyncConflict(id: "slist-a")])),
            ("deleted", SetlistSyncResult(setlists: [], tombstones: [SetlistTombstone(id: "slist-a")]))
        ]
        for (label, answer) in answers {
            let store = try OfflineStore(path: nil)
            let (account, sent) = try await openWithList(store)
            // A newer edit is made while the request is out.
            _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { current in
                guard var list = current else { return .unchanged }
                list.name = "Newer"
                return .save(list)
            }
            _ = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: answer)
            let all = try await rows(store)
            #expect(all.count == 1, "\(label): no extra list")
            #expect(all[0].setlist.id == "slist-a" && all[0].setlist.name == "Newer" && all[0].isMarked, "\(label): newer edit kept and still marked")
        }
    }

    @Test("a list missing from the account's answer with no deletion note is not a save")
    func absentIsNotSaved() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let result = try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: SetlistSyncResult(setlists: []))
        #expect(result.status == .notSaved)
        #expect(try await rows(store).first?.isMarked == true)
    }

    @Test("a paused answer keeps the mark; an answer for a closed account writes nothing")
    func pausedAndStale() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)
        let paused = try await store.applySetlistSendAnswer(
            openId: account.openId, sent: sent, result: SetlistSyncResult(setlists: [accountCopy(name: "Sunday", songs: sent.setlist.songs)], readOnly: true)
        )
        #expect(paused.status == .paused)
        #expect(try await rows(store).first?.isMarked == true)
        _ = try await store.closeAccount(openId: account.openId)
        let stale = try await store.applySetlistSendAnswer(
            openId: account.openId, sent: sent, result: SetlistSyncResult(setlists: [accountCopy(name: "Sunday", songs: sent.setlist.songs)])
        )
        #expect(stale.status == .stale)
        #expect(try await rows(store).first?.isMarked == true)
    }

    @Test("a removal clears when the account no longer has the list, and stays when it still does")
    func removal() async throws {
        let store = try OfflineStore(path: nil)
        let (account, _) = try await openWithList(store)
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in .remove }
        let row = try #require(try await rows(store).first)
        let sent = SentChange(itemId: "slist-a", changeId: row.changeId)
        let still = try await store.applySetlistRemovalAnswer(openId: account.openId, sent: sent, result: SetlistSyncResult(setlists: [accountCopy(name: "x", songs: [])]))
        #expect(still.status == .notSaved)
        #expect(try await rows(store).count == 1)
        let gone = try await store.applySetlistRemovalAnswer(openId: account.openId, sent: sent, result: SetlistSyncResult(setlists: []))
        #expect(gone.cleared == 1)
        #expect(try await rows(store).isEmpty)
    }

    @Test("a full read replaces unmarked lists, adds new ones, removes unmarked ones the account lacks, and leaves marked ones")
    func fullRead() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithList(store)   // slist-a is marked
        let confirmed = Setlist(id: "slist-b", name: "B", songs: [])
        let sentB = try await { () -> SentSetlist in
            _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-b") { _ in .save(confirmed) }
            let row = try #require(try await store.savedSetlistRows(owner: account.owner).first { $0.setlist.id == "slist-b" })
            return SentSetlist(setlist: row.setlist, changeId: row.changeId)
        }()
        _ = try await store.applySetlistSendAnswer(
            openId: account.openId, sent: sentB,
            result: SetlistSyncResult(setlists: [Setlist(id: "slist-b", name: "B", songs: [], updatedAt: "2026-12-25 09:00:00")])
        )
        _ = sent
        let fresh = [Setlist(id: "slist-a", name: "Theirs", songs: []), Setlist(id: "slist-c", name: "C", songs: [], updatedAt: "2026-12-26 11:00:00")]
        _ = try await store.applySetlistsRead(openId: account.openId, account: fresh)
        let all = try await rows(store)
        #expect(all.map(\.setlist.id) == ["slist-a", "slist-c"])
        #expect(all[0].setlist.name == "Sunday" && all[0].isMarked)
        #expect(all[1].setlist.name == "C" && !all[1].isMarked && all[1].accountUpdatedAt == "2026-12-26 11:00:00")
    }
}
