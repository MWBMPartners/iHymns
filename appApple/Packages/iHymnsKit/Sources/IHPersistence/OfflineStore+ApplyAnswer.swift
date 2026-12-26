// OfflineStore+ApplyAnswer.swift
// IHPersistence
//
// ELI5: The only place an answer from the account is written onto the device for favourites. Each function checks
// that the same account is still open, that the answer was a real save, and that the edit it answers is still the
// latest one, all inside one all-or-nothing database write.
//
// DETAILED: #2300 plan rules R6 and R7. A mark (`changeId`) is cleared only when: (1) the account's `openId` is the
// one that made the request, (2) the answer is not read-only and not truncated, (3) the answer shows the change was
// taken, and (4) the row's `changeId` is still the one that was sent. If only (4) fails, a newer edit exists and the
// row stays marked. A full read (R7) changes unmarked rows only. Set lists are in `OfflineStore+ApplyAnswerSetlists`.
// Nothing here makes a network request.
import Foundation
import GRDB
import IHModels

/// One item as it was when a request was built: which item, and which edit of it was sent.
public struct SentChange: Sendable, Equatable {
    public let itemId: String
    public let changeId: String

    public init(itemId: String, changeId: String) {
        self.itemId = itemId
        self.changeId = changeId
    }
}

/// What applying an answer did.
public enum ApplyStatus: Sendable, Equatable {
    /// The answer was applied (some marks may still remain, see `ApplyResult.cleared`).
    case applied
    /// The account that made the request is no longer the open one. Nothing was written.
    case stale
    /// The site only read the request (saving is paused). Marks stay.
    case paused
    /// The answer was not a real save (for example cut short). Marks stay.
    case notSaved
}

public struct ApplyResult: Sendable, Equatable {
    public let status: ApplyStatus
    /// Marks cleared by this answer.
    public let cleared: Int
    /// The list the person's unsent edit was moved to because the account no longer had it, when that happened.
    public let relocatedTo: String?
    /// The complete picture after the write. `nil` only when the answer was stale.
    public let snapshot: SavedItemsSnapshot?

    static let stale = ApplyResult(status: .stale, cleared: 0, relocatedTo: nil, snapshot: nil)
}

extension OfflineStore {
    /// The open record when `openId` is still the open one, else nil.
    static func stillOpen(_ database: Database, openId: String) throws -> AccountOnDeviceRecord? {
        try AccountOnDeviceRecord.filter(Column("openId") == openId && Column("closedAt") == nil).fetchOne(database)
    }

    /// Applies the answer to a group of favourite additions (R6).
    public func applyFavoriteAddAnswer(
        openId: String, sent: [SentChange], account: [FavoriteEntry], readOnly: Bool, truncated: Bool
    ) async throws -> ApplyResult {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            guard let open = try Self.stillOpen(database, openId: openId) else { return .stale }
            let owner = SavedOwner.account(open.accountId)
            func result(_ status: ApplyStatus, _ cleared: Int) throws -> ApplyResult {
                ApplyResult(
                    status: status, cleared: cleared, relocatedTo: nil, snapshot: try Self.snapshot(database, owner: owner, number: clock.next())
                )
            }
            if readOnly { return try result(.paused, 0) }
            if truncated { return try result(.notSaved, 0) }
            let present = Set(account.map(\.songId.rawValue))
            var cleared = 0
            for change in sent where present.contains(change.itemId) {
                guard var row = try SavedFavoriteRecord.fetchOne(database, key: ["owner": owner.rawValue, "songId": change.itemId]),
                      !row.isRemoved, row.changeId == change.changeId else { continue }
                row.changeId = ""
                try row.update(database)
                cleared += 1
            }
            return try result(.applied, cleared)
        }
    }

    /// Applies the answer to one favourite removal (the request succeeded).
    public func applyFavoriteRemovalAnswer(openId: String, sent: SentChange) async throws -> ApplyResult {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            guard let open = try Self.stillOpen(database, openId: openId) else { return .stale }
            let owner = SavedOwner.account(open.accountId)
            var cleared = 0
            if let row = try SavedFavoriteRecord.fetchOne(database, key: ["owner": owner.rawValue, "songId": sent.itemId]),
               row.isRemoved, row.changeId == sent.changeId {
                try row.delete(database)
                cleared = 1
            }
            return ApplyResult(
                status: .applied, cleared: cleared, relocatedTo: nil, snapshot: try Self.snapshot(database, owner: owner, number: clock.next())
            )
        }
    }

    /// Applies a full read of the account's favourites (R7): unmarked rows are made to match the account; marked
    /// rows are not touched.
    public func applyFavoritesRead(openId: String, account: [FavoriteEntry], now: Date = Date()) async throws -> ApplyResult {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            guard let open = try Self.stillOpen(database, openId: openId) else { return .stale }
            let owner = SavedOwner.account(open.accountId)
            let stored = try SavedFavoriteRecord.filter(Column("owner") == owner.rawValue).fetchAll(database)
            let byId = Dictionary(uniqueKeysWithValues: stored.map { ($0.songId, $0) })
            let present = Set(account.map(\.songId.rawValue))
            for entry in account {
                if var row = byId[entry.songId.rawValue] {
                    guard row.changeId.isEmpty else { continue }
                    let tags = CachedFavorite.encodeTags(entry.tags)
                    if row.tagsJson != tags {
                        row.tagsJson = tags
                        try row.update(database)
                    }
                } else {
                    let favorite = FavoriteSong(songId: entry.songId, tags: entry.tags, addedAt: now)
                    try SavedFavoriteRecord(owner: owner, favorite: favorite, isRemoved: false, changeId: "", editedAt: now).insert(database)
                }
            }
            for row in stored where row.changeId.isEmpty && !present.contains(row.songId) {
                try row.delete(database)
            }
            return ApplyResult(
                status: .applied, cleared: 0, relocatedTo: nil, snapshot: try Self.snapshot(database, owner: owner, number: clock.next())
            )
        }
    }
}
