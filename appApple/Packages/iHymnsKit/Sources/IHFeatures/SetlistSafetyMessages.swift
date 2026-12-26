// SetlistSafetyMessages.swift
// IHFeatures
//
// ELI5: The plain sentences the "Recently deleted" and "Earlier versions" screens, the Undo bar and Duplicate
// show. They are the app's own words, never the server's, and match the website's wording.
//
// DETAILED: #2300 phase A5, rule #35. Every refusal is read from `AccountRefusal` (HTTP status plus the machine
// reason word). The wording follows the website's `setlist.js` (`renderRecentlyDeleted`, `renderVersionsScreen`,
// `_restoreDeleted`, `_deleteForever`, `_useVersion`); `tests/test-apple-setlist-safety.js` checks the key
// phrases still agree.
import IHAPI
import IHModels

enum SetlistSafetyMessages {
    // MARK: Undo bar

    static func deleted(_ name: String) -> String { "Deleted \u{201C}\(name)\u{201D}." }
    static let undoHint = "Brings the set list back. You have ten seconds."
    static let keptNote = "Set lists you delete are kept in your account for 30 days under Recently Deleted."

    // MARK: Duplicate

    static func duplicated(_ name: String) -> String { "Made \u{201C}\(name)\u{201D}." }

    // MARK: Recently deleted

    static let deletedTitle = "Recently Deleted"
    static let deletedIntro = "Set lists you deleted are kept in your account for 30 days."
    static let deletedEmpty = "Nothing here. Set lists you delete will show up here for 30 days."
    static let deletedNotAvailable = "This site does not keep deleted set lists yet."
    static let signedOut = "Sign in to see set lists you deleted. Deleted set lists are kept in your account, not on this device."
    static let confirmForGoodTitle = "Delete for Good"
    static let confirmForGoodMessage = "Delete this set list for good? It cannot be brought back afterwards."
    static let restored = "Restored as a new set list."
    static let deletedForGood = "Deleted for good."
    static let goneAlready = "That set list is no longer in Recently Deleted."

    static func loadDeletedFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil: return offline
        case 401?: return "Sign in again to see the set lists you deleted."
        default: return "Your recently deleted set lists could not be loaded. Please try again."
        }
    }

    static func restoreFailure(_ refusal: AccountRefusal) -> String {
        if refusal.isSavingPaused { return savingPaused("restored") }
        if refusal.status == 404 && refusal.reason == .deletedNotFound { return goneAlready }
        if refusal.reason == .setlistLive { return "A set list with that name already exists again, so this one was left as it is." }
        if refusal.status == nil { return offline }
        return "That set list could not be restored. Please try again."
    }

    static func forGoodFailure(_ refusal: AccountRefusal) -> String {
        if refusal.isSavingPaused { return savingPaused("deleted for good") }
        if refusal.status == 404 { return goneAlready }
        if refusal.status == nil { return offline }
        return "That set list could not be deleted for good. Please try again."
    }

    // MARK: Earlier versions

    static let versionsTitle = "Earlier Versions"
    static let versionsEmpty = "No earlier versions yet. A copy is kept when another device, a collaborator or a shared link changes this set list."
    static let versionsNotAvailable = "Earlier versions are not available on this site yet."
    static let confirmUseVersionTitle = "Use This Version"
    static let confirmUseVersionMessage = "Use this version? What the list says now is saved first, so you can come back to it from this same screen."
    static let versionUsed = "Done. The set list now shows that version."
    static let currentNotSaved = "What this set list says now could not be saved to your account first, so nothing was changed. Check your connection and try again."

    static func versionLabel(_ version: SetlistVersion) -> String {
        if version.reason == "refused" { return "A change from another device that was not kept" }
        if version.changedByKind == "collaborator" { return "Before a change by a collaborator" }
        if version.changedByKind == "share_link" { return "Before a change through a shared link" }
        return "Before a change from another device"
    }

    static func loadVersionsFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil: return offline
        case 401?: return "Sign in again to see earlier versions."
        default: return "Earlier versions could not be loaded. Please try again."
        }
    }

    static func useVersionFailure(_ error: Error) -> String {
        if let failure = error as? SetlistVersionRestoreFailure, failure == .currentCopyNotSaved { return currentNotSaved }
        let refusal = AccountRefusal(error)
        if refusal.isSavingPaused { return savingPaused("changed") }
        if refusal.reason == .setlistGone { return "This set list no longer exists, so the version cannot be used here." }
        if refusal.reason == .versionsUnavailable { return versionsNotAvailable }
        if refusal.reason == .versionNotFound { return "That version is no longer kept. Please open Earlier Versions again." }
        if refusal.status == nil { return offline }
        return "That version could not be used. Please try again."
    }

    // MARK: Shared

    static let offline = "You're offline, or iHymns could not be reached. Check your connection and try again."
    static let unavailableSong = "Song not available"

    static func savingPaused(_ what: String) -> String {
        "Saving to your account is paused on this site, so nothing can be \(what) right now."
    }

    static func songCount(_ n: Int) -> String { n == 1 ? "1 song" : "\(n) songs" }
}
