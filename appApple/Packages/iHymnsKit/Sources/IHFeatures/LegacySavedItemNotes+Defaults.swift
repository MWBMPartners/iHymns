// LegacySavedItemNotes+Defaults.swift
// IHFeatures
//
// ELI5: Reads the older owner notes once, before the notebook opens, so the one-off copy into the new tables can
// give every old item its right owner.
//
// DETAILED: #2300 plan section 7 step 4. The notes are in `UserDefaults`; the database migration is given them as
// a plain value instead of reading them itself. Nothing is changed or cleared here.
import Foundation
import IHModels
import IHPersistence

extension LegacySavedItemNotes {
    /// The older notes as they stand now.
    static func readFromDefaults(_ defaults: UserDefaults = .standard) -> LegacySavedItemNotes {
        let owner = DataOwnerStore(defaults: defaults)
        let setAside = SetAsideStore(defaults: defaults).load()
        return LegacySavedItemNotes(
            ownerId: owner.ownerId,
            hasUnansweredAsk: owner.pendingAskUserId != nil || owner.decisionOwed,
            setAsideFavorites: setAside.favorites,
            setAsideSetlists: setAside.setlists,
            editStamps: SetlistEditStampStore(defaults: defaults).snapshot()
        )
    }
}
