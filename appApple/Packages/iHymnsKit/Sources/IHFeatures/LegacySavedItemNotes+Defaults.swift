// LegacySavedItemNotes+Defaults.swift
// IHFeatures
//
// ELI5: Reads the older owner notes once, before the notebook opens, so the one-off copy into the new tables can
// give every old item its right owner. Once the old tables are gone, the notes are forgotten too.
//
// DETAILED: #2300 plan section 7 steps 4 and 5. The notes are in `UserDefaults`; the database migration is given them
// as a plain value instead of reading them itself. Reading changes nothing. `forgetFromDefaults()` removes them, and the
// app calls it only after the store reports that the old tables were removed (every old row has a new one), so a note
// is never removed while an old table that needs it is still there. The key names are kept here as plain text because
// the types that used to own them are deleted.
import Foundation
import IHModels
import IHPersistence

extension LegacySavedItemNotes {
    private static let ownerKey = "ihDataOwnerUserId"
    private static let askKey = "ihMergeAskPendingUserId"
    private static let owedKey = "ihDecisionOwedAfterSignIn"
    private static let setAsideKey = "ihSetAsideItems"
    private static let editStampsKey = "ihSetlistEditStamps"
    private static let syncedAtPrefix = "ihSetlistSyncedAt."

    /// What the old "keep only on this device" box held.
    private struct SetAside: Decodable {
        var setlists: [Setlist] = []
        var favorites: [FavoriteSong] = []
    }

    /// The older notes as they stand now.
    static func readFromDefaults(_ defaults: UserDefaults = .standard) -> LegacySavedItemNotes {
        let setAside = defaults.data(forKey: setAsideKey).flatMap { try? JSONDecoder().decode(SetAside.self, from: $0) } ?? SetAside()
        return LegacySavedItemNotes(
            ownerId: defaults.object(forKey: ownerKey) == nil ? nil : defaults.integer(forKey: ownerKey),
            hasUnansweredAsk: defaults.object(forKey: askKey) != nil || defaults.bool(forKey: owedKey),
            setAsideFavorites: setAside.favorites,
            setAsideSetlists: setAside.setlists,
            editStamps: (defaults.dictionary(forKey: editStampsKey) as? [String: Double]) ?? [:]
        )
    }

    /// Removes every older note. Call it only once the store says the old tables were removed.
    static func forgetFromDefaults(_ defaults: UserDefaults = .standard) {
        for key in [ownerKey, askKey, owedKey, setAsideKey, editStampsKey] { defaults.removeObject(forKey: key) }
        for key in defaults.dictionaryRepresentation().keys where key.hasPrefix(syncedAtPrefix) { defaults.removeObject(forKey: key) }
    }
}
