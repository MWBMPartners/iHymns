// OfflineStore+SavedItemsMigration.swift
// IHPersistence
//
// ELI5: Creates the new saved-item tables and copies what the older tables hold into them. The older tables are
// left exactly as they were.
//
// DETAILED: #2300 plan section 7. Migration v9 COPIES, never moves. The old owner and set-aside notes live in
// `UserDefaults`, which a database migration should not read, so the app reads them once before opening the
// store and passes them in as a plain `LegacySavedItemNotes` value. The app never guesses an owner: a row with
// no recorded owner, an unanswered question, or a place in the set-aside box becomes a `device` row.
import Foundation
import GRDB
import IHModels

/// The old owner notes, as a plain value for the one-off copy.
public struct LegacySavedItemNotes: Sendable, Equatable {
    public var ownerId: Int?
    /// True when a merge question was open or owed.
    public var hasUnansweredAsk: Bool
    public var setAsideFavorites: [FavoriteSong]
    public var setAsideSetlists: [Setlist]
    /// Set-list id to the time (seconds since 1970) of its last edit made here.
    public var editStamps: [String: Double]

    public init(
        ownerId: Int? = nil,
        hasUnansweredAsk: Bool = false,
        setAsideFavorites: [FavoriteSong] = [],
        setAsideSetlists: [Setlist] = [],
        editStamps: [String: Double] = [:]
    ) {
        self.ownerId = ownerId
        self.hasUnansweredAsk = hasUnansweredAsk
        self.setAsideFavorites = setAsideFavorites
        self.setAsideSetlists = setAsideSetlists
        self.editStamps = editStamps
    }

    public static let none = LegacySavedItemNotes()

    /// The owner of the old rows: the recorded account, or the device when none is recorded or a question is open.
    var rowOwner: SavedOwner {
        guard let ownerId, !hasUnansweredAsk else { return .device }
        return .account(ownerId)
    }
}

extension OfflineStore {
    static let savedItemsMigrationName = "v9CreateSavedItems"

    static func createSavedItemTables(_ database: Database, legacy: LegacySavedItemNotes) throws {
        try database.create(table: "saved_favorite") { table in
            table.column("owner", .text).notNull()
            table.column("songId", .text).notNull()
            table.column("title", .text).notNull()
            table.column("songbookAbbreviation", .text).notNull()
            table.column("number", .integer)
            table.column("tagsJson", .text).notNull()
            table.column("addedAt", .datetime).notNull()
            table.column("isRemoved", .boolean).notNull().defaults(to: false)
            table.column("changeId", .text).notNull().defaults(to: "")
            table.column("editedAt", .datetime).notNull()
            table.primaryKey(["owner", "songId"])
        }
        try database.create(table: "saved_setlist") { table in
            table.column("owner", .text).notNull()
            table.column("setlistId", .text).notNull()
            table.column("name", .text).notNull()
            table.column("songsJson", .text).notNull()
            table.column("createdAt", .text)
            table.column("updatedAt", .text)
            table.column("extrasJson", .text)
            table.column("isRemoved", .boolean).notNull().defaults(to: false)
            table.column("changeId", .text).notNull().defaults(to: "")
            table.column("editedAt", .datetime).notNull()
            table.column("accountUpdatedAt", .text).notNull().defaults(to: "")
            table.primaryKey(["owner", "setlistId"])
        }
        // Written once by the copy: whose old rows the old tables hold (empty when they were the device's own).
        try database.create(table: "legacy_copy_note") { table in table.column("ownerId", .integer) }
        try database.execute(sql: "INSERT INTO legacy_copy_note (ownerId) VALUES (?)", arguments: [legacy.ownerId.flatMap { legacy.hasUnansweredAsk ? nil : $0 }])
        try copyOldSavedItems(database, legacy: legacy)
    }

    private static func copyOldSavedItems(_ database: Database, legacy: LegacySavedItemNotes) throws {
        let owner = legacy.rowOwner
        let isDevice = owner.isDevice
        for old in try CachedFavorite.fetchAll(database) {
            try SavedFavoriteRecord(owner: owner, old: old).insert(database)
        }
        for op in try PendingFavoriteOp.order(Column("createdAt")).fetchAll(database) {
            var record = try SavedFavoriteRecord.fetchOne(database, key: ["owner": owner.rawValue, "songId": op.songId])
                ?? SavedFavoriteRecord(owner: owner, op: op)
            switch op.kind {
            case .add:
                record.isRemoved = false
                record.title = op.title
                record.songbookAbbreviation = op.songbookAbbreviation
                record.number = op.number
                record.tagsJson = op.tagsJson
            case .remove:
                if isDevice { _ = try record.delete(database); continue }
                record.isRemoved = true
            case nil:
                continue
            }
            record.changeId = isDevice ? "" : UUID().uuidString
            record.editedAt = op.createdAt
            try record.save(database)
        }
        for old in try CachedSetlist.fetchAll(database) {
            let stamp = legacy.editStamps[old.setlistId].map { Date(timeIntervalSince1970: $0) }
            try SavedSetlistRecord(
                owner: owner, old: old, editedAt: stamp ?? old.localUpdatedAt, accountUpdatedAt: isDevice ? "" : (old.updatedAt ?? "")
            ).insert(database)
        }
        for op in try PendingSetlistOp.order(Column("queuedAt")).fetchAll(database) {
            let stamp = legacy.editStamps[op.setlistId].map { Date(timeIntervalSince1970: $0) }
            var record = try SavedSetlistRecord.fetchOne(database, key: ["owner": owner.rawValue, "setlistId": op.setlistId])
                ?? SavedSetlistRecord(owner: owner, op: op, isDevice: isDevice)
            switch op.kind {
            case .upsert:
                record.isRemoved = false
                record.name = op.name
                record.songsJson = op.songsJson
                record.createdAt = op.createdAt
                record.updatedAt = op.updatedAt
                record.extrasJson = op.extrasJson
            case .delete:
                if isDevice { _ = try record.delete(database); continue }
                record.isRemoved = true
            case nil:
                continue
            }
            record.changeId = isDevice ? "" : UUID().uuidString
            record.editedAt = stamp ?? op.queuedAt
            try record.save(database)
        }
        let now = Date()
        for favorite in legacy.setAsideFavorites {
            let record = SavedFavoriteRecord(owner: .device, favorite: favorite, isRemoved: false, changeId: "", editedAt: now)
            if var existing = try SavedFavoriteRecord.fetchOne(database, key: ["owner": SavedOwner.device.rawValue, "songId": record.songId]) {
                // Already kept on the device: keep the set-aside tags too.
                let merged = mergedTags(existing.tagsJson, record.tagsJson)
                if merged != existing.tagsJson { existing.tagsJson = merged; try existing.update(database) }
            } else {
                try record.insert(database)
            }
        }
        for setlist in legacy.setAsideSetlists {
            let record = SavedSetlistRecord(owner: .device, setlist: setlist, isRemoved: false, changeId: "", editedAt: now, accountUpdatedAt: "")
            guard let existing = try SavedSetlistRecord.fetchOne(database, key: ["owner": SavedOwner.device.rawValue, "setlistId": record.setlistId])
            else { try record.insert(database); continue }
            if sameListContent(existing, record) { continue }
            // Same id, different content: kept as a second list, never dropped.
            let copy = Setlist(id: Setlist.makeId(), name: "\(setlist.name) (from this device)", songs: setlist.songs, extras: relocatedExtras(setlist.extras))
            try SavedSetlistRecord(owner: .device, setlist: copy, isRemoved: false, changeId: "", editedAt: now, accountUpdatedAt: "").insert(database)
        }
    }
}

extension SavedFavoriteRecord {
    /// Copies an old row field for field, so an old row with an unreadable song id still arrives.
    fileprivate init(owner: SavedOwner, old: CachedFavorite) {
        self.owner = owner.rawValue
        songId = old.songId
        title = old.title
        songbookAbbreviation = old.songbookAbbreviation
        number = old.number
        tagsJson = old.tagsJson
        addedAt = old.addedAt
        isRemoved = false
        changeId = ""
        editedAt = old.addedAt
    }

    fileprivate init(owner: SavedOwner, op: PendingFavoriteOp) {
        self.owner = owner.rawValue
        songId = op.songId
        title = op.title
        songbookAbbreviation = op.songbookAbbreviation
        number = op.number
        tagsJson = op.tagsJson
        addedAt = op.createdAt
        isRemoved = false
        changeId = ""
        editedAt = op.createdAt
    }
}

extension SavedSetlistRecord {
    fileprivate init(owner: SavedOwner, old: CachedSetlist, editedAt: Date, accountUpdatedAt: String) {
        self.owner = owner.rawValue
        setlistId = old.setlistId
        name = old.name
        songsJson = old.songsJson
        createdAt = old.createdAt
        updatedAt = old.updatedAt
        extrasJson = old.extrasJson
        isRemoved = false
        changeId = ""
        self.editedAt = editedAt
        self.accountUpdatedAt = accountUpdatedAt
    }

    fileprivate init(owner: SavedOwner, op: PendingSetlistOp, isDevice: Bool) {
        self.owner = owner.rawValue
        setlistId = op.setlistId
        name = op.name
        songsJson = op.songsJson
        createdAt = op.createdAt
        updatedAt = op.updatedAt
        extrasJson = op.extrasJson
        isRemoved = false
        changeId = ""
        editedAt = op.queuedAt
        accountUpdatedAt = ""
    }
}
