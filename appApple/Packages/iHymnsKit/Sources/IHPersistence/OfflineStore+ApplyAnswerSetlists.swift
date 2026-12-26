// OfflineStore+ApplyAnswerSetlists.swift
// IHPersistence
//
// ELI5: The only place an answer from the account is written onto the device for set lists. It follows the table in
// the plan: saved, the account kept its copy, the account kept ours, or the list was deleted elsewhere.
//
// DETAILED: #2300 plan rules R6 to R8. The account decides every clash (the newest change wins, by the server's
// clock). Each function runs in one transaction. A list edited again while its answer was on the way is never
// replaced by that answer: the row stays marked and goes again.
import Foundation
import GRDB
import IHModels

/// A set list as it was when its request was built.
public struct SentSetlist: Sendable, Equatable {
    public let setlist: Setlist
    public let changeId: String

    public init(setlist: Setlist, changeId: String) {
        self.setlist = setlist
        self.changeId = changeId
    }
}

extension OfflineStore {
    /// Applies the answer to sending one set list (R6 to R8).
    public func applySetlistSendAnswer(
        openId: String, sent: SentSetlist, result: SetlistSyncResult, now: Date = Date()
    ) async throws -> ApplyResult {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            guard let open = try Self.stillOpen(database, openId: openId) else { return .stale }
            let owner = SavedOwner.account(open.accountId)
            func finish(_ status: ApplyStatus, _ cleared: Int, relocatedTo: String? = nil) throws -> ApplyResult {
                ApplyResult(
                    status: status, cleared: cleared, relocatedTo: relocatedTo,
                    snapshot: try Self.snapshot(database, owner: owner, number: clock.next())
                )
            }
            if result.readOnly { return try finish(.paused, 0) }
            let id = sent.setlist.id
            guard var row = try SavedSetlistRecord.fetchOne(database, key: ["owner": owner.rawValue, "setlistId": id]),
                  !row.isRemoved else { return try finish(.applied, 0) }
            let latest = row.changeId == sent.changeId
            let accountCopy = result.setlists.first { $0.id == id }
            guard let accountCopy else {
                guard result.tombstones.contains(where: { $0.id == id }) else { return try finish(.notSaved, 0) }
                // Deleted elsewhere, edited here: the edited version stays as a new list.
                guard latest else { return try finish(.applied, 0) }
                let copy = Self.newListRecord(owner: owner, from: row, name: row.name, now: now)
                try row.delete(database)
                try copy.insert(database)
                return try finish(.applied, 1, relocatedTo: copy.setlistId)
            }
            let accountStamp = accountCopy.updatedAt ?? row.accountUpdatedAt
            let conflict = result.conflicts.first { $0.id == id }
            if conflict == nil || conflict?.resolution == "device" {
                // Saved (or the sent copy won the clash): the account has this version.
                if latest {
                    row.changeId = ""
                    row.accountUpdatedAt = accountStamp
                    try row.update(database)
                    return try finish(.applied, 1)
                }
                if accountCopy.name == sent.setlist.name, accountCopy.songs == sent.setlist.songs {
                    row.accountUpdatedAt = accountStamp
                    try row.update(database)
                }
                return try finish(.applied, 0)
            }
            guard latest else { return try finish(.applied, 0) }
            if conflict?.resolution == "account" {
                // The account's copy stays; this device's version is in Earlier versions on the account.
                try Self.takeAccountCopy(database, owner: owner, row: row, accountCopy: accountCopy)
                return try finish(.applied, 1)
            }
            // A clash with no usable `resolution` (an older server): take the account's copy and keep this device's
            // version as a new list, in the same transaction.
            let copy = Self.newListRecord(owner: owner, from: row, name: "\(row.name) (from this device)", now: now)
            try Self.takeAccountCopy(database, owner: owner, row: row, accountCopy: accountCopy)
            try copy.insert(database)
            return try finish(.applied, 1, relocatedTo: copy.setlistId)
        }
    }

    /// Applies the answer to removing one set list (the request was a merge naming it in `deleted`).
    public func applySetlistRemovalAnswer(openId: String, sent: SentChange, result: SetlistSyncResult) async throws -> ApplyResult {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            guard let open = try Self.stillOpen(database, openId: openId) else { return .stale }
            let owner = SavedOwner.account(open.accountId)
            func finish(_ status: ApplyStatus, _ cleared: Int) throws -> ApplyResult {
                ApplyResult(
                    status: status, cleared: cleared, relocatedTo: nil, snapshot: try Self.snapshot(database, owner: owner, number: clock.next())
                )
            }
            if result.readOnly { return try finish(.paused, 0) }
            guard let row = try SavedSetlistRecord.fetchOne(database, key: ["owner": owner.rawValue, "setlistId": sent.itemId]),
                  row.isRemoved, row.changeId == sent.changeId else { return try finish(.applied, 0) }
            // The removed list must be absent from the account's answer.
            if result.setlists.contains(where: { $0.id == sent.itemId }) { return try finish(.notSaved, 0) }
            try row.delete(database)
            return try finish(.applied, 1)
        }
    }

    /// Applies a full read of the account's set lists (R7): unmarked rows are made to match the account; marked rows
    /// are not touched.
    public func applySetlistsRead(openId: String, account: [Setlist], now: Date = Date()) async throws -> ApplyResult {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            guard let open = try Self.stillOpen(database, openId: openId) else { return .stale }
            let owner = SavedOwner.account(open.accountId)
            let stored = try SavedSetlistRecord.filter(Column("owner") == owner.rawValue).fetchAll(database)
            let byId = Dictionary(uniqueKeysWithValues: stored.map { ($0.setlistId, $0) })
            let present = Set(account.map(\.id))
            for list in account {
                let stamp = list.updatedAt ?? ""
                if let row = byId[list.id] {
                    guard row.changeId.isEmpty else { continue }
                    try SavedSetlistRecord(
                        owner: owner, setlist: list, isRemoved: false, changeId: "", editedAt: row.editedAt, accountUpdatedAt: stamp
                    ).save(database)
                } else {
                    try SavedSetlistRecord(
                        owner: owner, setlist: list, isRemoved: false, changeId: "", editedAt: now, accountUpdatedAt: stamp
                    ).insert(database)
                }
            }
            for row in stored where row.changeId.isEmpty && !present.contains(row.setlistId) {
                try row.delete(database)
            }
            return ApplyResult(
                status: .applied, cleared: 0, relocatedTo: nil, snapshot: try Self.snapshot(database, owner: owner, number: clock.next())
            )
        }
    }

    /// Fields that belong to the original list itself (its expiry, share links and collaborators) and so are not carried
    /// onto a new list made from its content.
    static let ownExtraKeys: Set<String> = ["expiresAt", "shareId", "shareToken", "shares", "shareLinks", "collaborators", "editors"]

    /// `extras` without the fields in `ownExtraKeys`.
    static func relocatedExtras(_ extras: [String: JSONValue]) -> [String: JSONValue] {
        extras.filter { !ownExtraKeys.contains($0.key) }
    }

    /// A new marked row holding `row`'s content under a new id, named `name`.
    private static func newListRecord(owner: SavedOwner, from row: SavedSetlistRecord, name: String, now: Date) -> SavedSetlistRecord {
        var list = row.toSetlist()
        list = Setlist(id: Setlist.makeId(), name: name, songs: list.songs, createdAt: nil, updatedAt: nil, extras: relocatedExtras(list.extras))
        return SavedSetlistRecord(
            owner: owner, setlist: list, isRemoved: false, changeId: newChangeId(for: owner), editedAt: row.editedAt, accountUpdatedAt: ""
        )
    }

    /// Replaces `row` with the account's copy, unmarked.
    private static func takeAccountCopy(_ database: Database, owner: SavedOwner, row: SavedSetlistRecord, accountCopy: Setlist) throws {
        try SavedSetlistRecord(
            owner: owner, setlist: accountCopy, isRemoved: false, changeId: "", editedAt: row.editedAt,
            accountUpdatedAt: accountCopy.updatedAt ?? ""
        ).save(database)
    }
}
