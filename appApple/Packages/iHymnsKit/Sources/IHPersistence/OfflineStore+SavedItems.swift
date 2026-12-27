// OfflineStore+SavedItems.swift
// IHPersistence
//
// ELI5: The only ways to change or read the saved favourites and set lists: every change is one all-or-nothing
// database write that also hands back the full picture for the screen.
//
// DETAILED: #2300 plan R1, R2 and section 4 ("chooses Add"). The edit functions receive the STORED item inside
// the transaction, never a copy held by a screen, so quick edits in a row all land. A row owned by `device` is
// never marked, because it is never sent. Nothing here makes a network request.
import Foundation
import GRDB
import IHModels

extension OfflineStore {
    // MARK: - Edits (R1)

    /// Applies `transform` to the stored favourite and saves the result, in one transaction.
    public func editFavorite(
        owner: SavedOwner,
        songId: SongID,
        now: Date = Date(),
        _ transform: @escaping @Sendable (FavoriteSong?) -> SavedEdit<FavoriteSong>
    ) async throws -> SavedItemsSnapshot {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            let key = ["owner": owner.rawValue, "songId": songId.rawValue]
            let stored = try SavedFavoriteRecord.fetchOne(database, key: key)
            let current = stored.flatMap { $0.isRemoved ? nil : $0.toFavoriteSong() }
            switch transform(current) {
            case .unchanged:
                break
            case .save(let favorite):
                guard favorite.songId == songId else { throw SavedItemsError.itemIdMismatch }
                try SavedFavoriteRecord(
                    owner: owner, favorite: favorite, isRemoved: false,
                    changeId: Self.newChangeId(for: owner), editedAt: now
                ).save(database)
            case .remove:
                guard var record = stored, !record.isRemoved else { break }
                if owner.isDevice {
                    try record.delete(database)
                } else {
                    record.isRemoved = true
                    record.changeId = Self.newChangeId(for: owner)
                    record.editedAt = now
                    try record.update(database)
                }
            }
            return try Self.snapshot(database, owner: owner, number: clock.next())
        }
    }

    /// Applies `transform` to the stored set list and saves the result, in one transaction.
    public func editSetlist(
        owner: SavedOwner,
        setlistId: String,
        now: Date = Date(),
        _ transform: @escaping @Sendable (Setlist?) -> SavedEdit<Setlist>
    ) async throws -> SavedItemsSnapshot {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            let key = ["owner": owner.rawValue, "setlistId": setlistId]
            let stored = try SavedSetlistRecord.fetchOne(database, key: key)
            let current = stored.flatMap { $0.isRemoved ? nil : $0.toSetlist() }
            switch transform(current) {
            case .unchanged:
                break
            case .save(let setlist):
                guard setlist.id == setlistId else { throw SavedItemsError.itemIdMismatch }
                try SavedSetlistRecord(
                    owner: owner, setlist: setlist, isRemoved: false, changeId: Self.newChangeId(for: owner),
                    editedAt: now, accountUpdatedAt: stored?.accountUpdatedAt ?? ""
                ).save(database)
            case .remove:
                guard var record = stored, !record.isRemoved else { break }
                if owner.isDevice {
                    try record.delete(database)
                } else {
                    record.isRemoved = true
                    record.changeId = Self.newChangeId(for: owner)
                    record.editedAt = now
                    try record.update(database)
                }
            }
            return try Self.snapshot(database, owner: owner, number: clock.next())
        }
    }

    // MARK: - Reads (R2)

    /// The complete picture for one owner, with a rising number.
    public func savedItemsSnapshot(owner: SavedOwner) async throws -> SavedItemsSnapshot {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            try Self.snapshot(database, owner: owner, number: clock.next())
        }
    }

    /// Every stored favourite row of one owner, including removed and marked ones.
    public func savedFavoriteRows(owner: SavedOwner) async throws -> [SavedFavoriteRow] {
        try await dbQueue.read { database in
            try SavedFavoriteRecord.filter(Column("owner") == owner.rawValue).order(Column("songId")).fetchAll(database)
                .compactMap { $0.toRow() }
        }
    }

    /// Every stored set-list row of one owner, including removed and marked ones.
    public func savedSetlistRows(owner: SavedOwner) async throws -> [SavedSetlistRow] {
        try await dbQueue.read { database in
            try SavedSetlistRecord.filter(Column("owner") == owner.rawValue).order(Column("setlistId")).fetchAll(database)
                .map { $0.toRow() }
        }
    }

    /// How many favourites and set lists are kept only on this device (for the question's wording).
    public func deviceOnlyCounts() async throws -> (favorites: Int, setlists: Int) {
        try await dbQueue.read { database in
            let favorites = try SavedFavoriteRecord.filter(Column("owner") == SavedOwner.device.rawValue).fetchCount(database)
            let setlists = try SavedSetlistRecord.filter(Column("owner") == SavedOwner.device.rawValue).fetchCount(database)
            return (favorites, setlists)
        }
    }

    // MARK: - Add to My Account

    /// Moves the items kept only on this device to `accountId`, as unsent. A device item the account already has with the
    /// same content is not duplicated. A favourite the account already has keeps the device's tags too (merged). A set
    /// list with the same id but different content stays as a new unsent list named "<name> (from this device)", so it is
    /// never dropped silently. An account row that is waiting to be removed is replaced by the device copy, because the
    /// person chose to add it.
    public func moveDeviceItemsToAccount(accountId: Int, now: Date = Date()) async throws -> SavedItemsSnapshot {
        let clock = savedItemsClock
        let target = SavedOwner.account(accountId)
        return try await dbQueue.write { database in
            for var device in try SavedFavoriteRecord.filter(Column("owner") == SavedOwner.device.rawValue).fetchAll(database) {
                let existing = try SavedFavoriteRecord.fetchOne(database, key: ["owner": target.rawValue, "songId": device.songId])
                try device.delete(database)
                if var existing, !existing.isRemoved {
                    // The account has it: keep the device's tags too. Only a real change is marked.
                    let merged = Self.mergedTags(existing.tagsJson, device.tagsJson)
                    if merged != existing.tagsJson {
                        existing.tagsJson = merged
                        existing.changeId = Self.newChangeId(for: target)
                        existing.editedAt = now
                        try existing.update(database)
                    }
                    continue
                }
                device.owner = target.rawValue
                device.changeId = Self.newChangeId(for: target)
                try device.save(database)
            }
            for var device in try SavedSetlistRecord.filter(Column("owner") == SavedOwner.device.rawValue).fetchAll(database) {
                let existing = try SavedSetlistRecord.fetchOne(database, key: ["owner": target.rawValue, "setlistId": device.setlistId])
                try device.delete(database)
                if let existing, !existing.isRemoved {
                    if Self.sameListContent(existing, device) { continue }
                    // Same id, different content: the device's version stays, as a new unsent list.
                    var copy = device.toSetlist()
                    copy = Setlist(id: Setlist.makeId(), name: "\(device.name) (from this device)", songs: copy.songs, extras: Self.relocatedExtras(copy.extras))
                    try SavedSetlistRecord(
                        owner: target, setlist: copy, isRemoved: false, changeId: Self.newChangeId(for: target),
                        editedAt: device.editedAt, accountUpdatedAt: ""
                    ).insert(database)
                    continue
                }
                device.owner = target.rawValue
                device.changeId = Self.newChangeId(for: target)
                device.accountUpdatedAt = existing?.accountUpdatedAt ?? ""
                try device.save(database)
            }
            return try Self.snapshot(database, owner: target, number: clock.next())
        }
    }

    /// The tags of `base` followed by any tag of `extra` that `base` lacks, in the stored text form.
    static func mergedTags(_ base: String, _ extra: String) -> String {
        let baseTags = CachedFavorite.decodeTags(base)
        let added = CachedFavorite.decodeTags(extra).filter { !baseTags.contains($0) }
        return added.isEmpty ? base : CachedFavorite.encodeTags(baseTags + added)
    }

    /// Whether two stored set lists hold the same name, songs and extra fields (such as the service plan). Fields that
    /// belong to one list alone (its expiry, share links and collaborators) are left out of the comparison.
    static func sameListContent(_ a: SavedSetlistRecord, _ b: SavedSetlistRecord) -> Bool {
        let first = a.toSetlist()
        let second = b.toSetlist()
        return first.name == second.name && first.songs == second.songs
            && relocatedExtras(first.extras) == relocatedExtras(second.extras)
    }

    // MARK: - Internals

    /// A new mark. A device-only row is never marked.
    static func newChangeId(for owner: SavedOwner) -> String {
        owner.isDevice ? "" : UUID().uuidString
    }

    static func snapshot(_ database: Database, owner: SavedOwner, number: Int) throws -> SavedItemsSnapshot {
        let favorites = try SavedFavoriteRecord
            .filter(Column("owner") == owner.rawValue && Column("isRemoved") == false)
            .order(Column("addedAt").desc, Column("songId"))
            .fetchAll(database)
            .compactMap { $0.toFavoriteSong() }
        let setlists = try SavedSetlistRecord
            .filter(Column("owner") == owner.rawValue && Column("isRemoved") == false)
            .order(Column("editedAt").desc, Column("setlistId"))
            .fetchAll(database)
            .map { $0.toSetlist() }
        let unsentFavorites = try SavedFavoriteRecord
            .filter(Column("owner") == owner.rawValue && Column("changeId") != "").fetchCount(database)
        let unsentSetlists = try SavedSetlistRecord
            .filter(Column("owner") == owner.rawValue && Column("changeId") != "").fetchCount(database)
        let deviceFavorites = try SavedFavoriteRecord.filter(Column("owner") == SavedOwner.device.rawValue).fetchCount(database)
        let deviceSetlists = try SavedSetlistRecord.filter(Column("owner") == SavedOwner.device.rawValue).fetchCount(database)
        return SavedItemsSnapshot(
            number: number, owner: owner, favorites: favorites, setlists: setlists,
            unsentCount: unsentFavorites + unsentSetlists, deviceOnlyCount: deviceFavorites + deviceSetlists
        )
    }
}
