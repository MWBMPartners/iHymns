// SavedItems.swift
// IHPersistence
//
// ELI5: The shapes the app uses to remember favourites and set lists beside two facts: whose they are, and
// whether the account has the latest version yet.
//
// DETAILED: #2300, plan `docs/plans/apple-accounts-simple-sync-2300.md` sections 1 to 3. Each saved item is one
// database row keyed by (`owner`, item id). `owner` is `device` or an account number. `changeId` is empty when
// the account has the row's version, and a new random id after every edit made here (a "mark"). `isRemoved`
// means the person removed the item here and the account has not confirmed that yet. The two row types below are
// internal GRDB records; the public value types are what the rest of the app sees.
import Foundation
import GRDB
import IHModels

/// Whose a saved item is: this device on its own, or one account.
public struct SavedOwner: Hashable, Sendable {
    public let rawValue: String

    public init(rawValue: String) { self.rawValue = rawValue }

    public static let device = SavedOwner(rawValue: "device")

    public static func account(_ accountId: Int) -> SavedOwner { SavedOwner(rawValue: String(accountId)) }

    public var isDevice: Bool { self == .device }
    public var accountId: Int? { Int(rawValue) }
}

/// What a caller's edit function decides for one item (R1).
public enum SavedEdit<Item: Sendable>: Sendable {
    case unchanged
    case save(Item)
    case remove
}

/// One favourite as stored, with its two facts.
public struct SavedFavoriteRow: Sendable, Equatable {
    public let owner: SavedOwner
    public let favorite: FavoriteSong
    public let isRemoved: Bool
    public let changeId: String
    public let editedAt: Date

    public var isMarked: Bool { !changeId.isEmpty }
}

/// One set list as stored, with its facts.
public struct SavedSetlistRow: Sendable, Equatable {
    public let owner: SavedOwner
    public let setlist: Setlist
    public let isRemoved: Bool
    public let changeId: String
    public let editedAt: Date
    public let accountUpdatedAt: String

    public var isMarked: Bool { !changeId.isEmpty }
}

/// Everything a screen needs after one transaction (R2). `number` rises with every transaction.
public struct SavedItemsSnapshot: Sendable, Equatable {
    public let number: Int
    public let owner: SavedOwner
    public let favorites: [FavoriteSong]
    public let setlists: [Setlist]
    public let unsentCount: Int
    public let deviceOnlyCount: Int
}

public enum SavedItemsError: Error, Sendable, Equatable {
    case itemIdMismatch
}

/// The rising number behind `SavedItemsSnapshot.number`. It is taken inside the database write, so the order of
/// the numbers is the order of the transactions.
final class SavedItemsClock: @unchecked Sendable {
    private let lock = NSLock()
    private var value = 0

    func next() -> Int {
        lock.lock()
        defer { lock.unlock() }
        value += 1
        return value
    }
}

struct SavedFavoriteRecord: Codable, FetchableRecord, PersistableRecord, Sendable, Equatable {
    static let databaseTableName = "saved_favorite"

    var owner: String
    var songId: String
    var title: String
    var songbookAbbreviation: String
    var number: Int?
    var tagsJson: String
    var addedAt: Date
    var isRemoved: Bool
    var changeId: String
    var editedAt: Date

    init(owner: SavedOwner, favorite: FavoriteSong, isRemoved: Bool, changeId: String, editedAt: Date) {
        self.owner = owner.rawValue
        songId = favorite.songId.rawValue
        title = favorite.title
        songbookAbbreviation = favorite.songbookAbbreviation
        number = favorite.number
        tagsJson = CachedFavorite.encodeTags(favorite.tags)
        addedAt = favorite.addedAt
        self.isRemoved = isRemoved
        self.changeId = changeId
        self.editedAt = editedAt
    }

    func toFavoriteSong() -> FavoriteSong? {
        guard let parsed = SongID(rawValue: songId) else { return nil }
        return FavoriteSong(
            songId: parsed, title: title, songbookAbbreviation: songbookAbbreviation, number: number,
            tags: CachedFavorite.decodeTags(tagsJson), addedAt: addedAt
        )
    }

    func toRow() -> SavedFavoriteRow? {
        toFavoriteSong().map {
            SavedFavoriteRow(owner: SavedOwner(rawValue: owner), favorite: $0, isRemoved: isRemoved, changeId: changeId, editedAt: editedAt)
        }
    }
}

struct SavedSetlistRecord: Codable, FetchableRecord, PersistableRecord, Sendable, Equatable {
    static let databaseTableName = "saved_setlist"

    var owner: String
    var setlistId: String
    var name: String
    var songsJson: String
    var createdAt: String?
    var updatedAt: String?
    var extrasJson: String?
    var isRemoved: Bool
    var changeId: String
    var editedAt: Date
    var accountUpdatedAt: String

    init(owner: SavedOwner, setlist: Setlist, isRemoved: Bool, changeId: String, editedAt: Date, accountUpdatedAt: String) {
        self.owner = owner.rawValue
        setlistId = setlist.id
        name = setlist.name
        songsJson = CachedSetlist.encodeSongs(setlist.songs)
        createdAt = setlist.createdAt
        updatedAt = setlist.updatedAt
        extrasJson = CachedSetlist.encodeExtras(setlist.extras)
        self.isRemoved = isRemoved
        self.changeId = changeId
        self.editedAt = editedAt
        self.accountUpdatedAt = accountUpdatedAt
    }

    func toSetlist() -> Setlist {
        Setlist(
            id: setlistId, name: name, songs: CachedSetlist.decodeSongs(songsJson), createdAt: createdAt,
            updatedAt: updatedAt, extras: CachedSetlist.decodeExtras(extrasJson)
        )
    }

    func toRow() -> SavedSetlistRow {
        SavedSetlistRow(
            owner: SavedOwner(rawValue: owner), setlist: toSetlist(), isRemoved: isRemoved, changeId: changeId,
            editedAt: editedAt, accountUpdatedAt: accountUpdatedAt
        )
    }
}
