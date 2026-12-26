// AppRootViewModel+SetlistSafety.swift
// IHFeatures
//
// ELI5: Duplicate a set list, look at set lists deleted in the last 30 days (and bring one back or throw it
// away for good), and look at earlier saved versions of a set list (and put one back).
//
// DETAILED: #2300 phase A5 (rules #35, #54 to #56, #62). Everything here goes through the existing
// `apiClient` and the one saved-items store and worker (`applySetlistEdit` / `syncAccount`); there is no
// second queue.
//  - Duplicate is made on the device: a NEW id, a copied name, the songs, and nothing else (see
//    `Setlist.duplicate(existingNames:)`). It is saved and synced like any new set list.
//  - Recently deleted and Earlier versions need the account, so they are offered only when the server knows the
//    account features (`offersAccountScreens`): an app newer than the server hides them.
//  - "Use this version" first makes sure the account holds what this device shows NOW (a push that must
//    succeed), because the server saves the current copy as an earlier version before it swaps the old one in.
//    If that push fails, nothing is restored, so the last good copy can never be lost (rule #62). The local copy
//    is then replaced from the server, never guessed.
//  - Restoring a deleted set list gives it a NEW id (the server's rule); the list is then fetched through the
//    normal pull.
import Foundation
import IHAPI
import IHModels

/// Why "Use this version" did not happen.
public enum SetlistVersionRestoreFailure: Error, Equatable {
    /// This device's current copy could not be sent to the account first, so nothing was restored.
    case currentCopyNotSaved
}

extension AppRootViewModel {
    /// Whether the account-backed set-list screens (Recently deleted, Earlier versions) are offered.
    public var offersSetlistHistory: Bool { offersAccountScreens && sessionState.isSignedIn }

    /// Makes a copy of `setlistId` and saves it. Returns the new set list, or nil if the original is unknown.
    ///
    /// ELI5: "Make another set list just like this one."
    @discardableResult
    public func duplicateSetlist(_ setlistId: String) async -> Setlist? {
        guard let original = setlists.first(where: { $0.id == setlistId }) else { return nil }
        let copy = original.duplicate(existingNames: setlists.map(\.name))
        await saveSetlistAsGiven(copy)
        return copy
    }

    // MARK: Recently deleted

    /// The set lists deleted (or expired) in the last 30 days.
    public func loadRecentlyDeletedSetlists() async throws -> DeletedSetlistsResult {
        try await apiClient.setlistsDeleted()
    }

    /// Brings a deleted set list back as a NEW set list, then pulls it in. Returns what the server made.
    @discardableResult
    public func restoreDeletedSetlist(_ setlistId: String) async throws -> RestoredSetlist {
        let restored = try await apiClient.setlistRestore(setlistId: setlistId)
        await refreshSetlistsFromServer()
        return restored
    }

    /// Throws away every kept copy of a deleted set list.
    public func deleteSetlistForGood(_ setlistId: String) async throws {
        _ = try await apiClient.setlistDeleteForever(setlistId: setlistId)
    }

    // MARK: Earlier versions

    /// The saved earlier versions of one set list.
    public func loadSetlistVersions(_ setlistId: String) async throws -> SetlistVersionsResult {
        try await apiClient.setlistVersions(setlistId: setlistId)
    }

    /// Puts an earlier version back. The current state is saved to the account first; if that cannot be done
    /// the restore does not happen. Afterwards this device's copy is replaced by the account's.
    public func useSetlistVersion(setlistId: String, versionId: Int) async throws {
        let session = syncMonitor.sessionNumber
        // 1. Send anything still waiting, so the account holds exactly what this device shows now. A set list that
        //    still has a mark after that is not confirmed by the account, so nothing is restored (rule #62).
        await syncAccount()
        guard await setlistHasNoMark(setlistId) else { throw SetlistVersionRestoreFailure.currentCopyNotSaved }
        // 2. The server saves that current copy as an earlier version, then writes the chosen one.
        try await apiClient.setlistVersionRestore(setlistId: setlistId, versionId: versionId)
        guard session == syncMonitor.sessionNumber else { return }
        // 3. Take the account's answer: the set list has no mark, so the read replaces it.
        await refreshSetlistsFromServer()
    }

    /// True when the account has this device's version of the set list (it is not marked), or the device has none.
    private func setlistHasNoMark(_ setlistId: String) async -> Bool {
        guard case .open(let account) = syncMonitor.accountState else { return false }
        guard let rows = try? await offlineStore.savedSetlistRows(owner: account.owner) else { return false }
        return rows.first { $0.setlist.id == setlistId }?.isMarked != true
    }
}
