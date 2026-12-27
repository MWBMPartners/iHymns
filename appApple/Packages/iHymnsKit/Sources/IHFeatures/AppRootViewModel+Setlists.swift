// AppRootViewModel+Setlists.swift
// IHFeatures
//
// ELI5: Everything about "what are my set lists, and how do I create, rename or delete one, add, remove or reorder its
// songs, and share it", reached through `AppRootViewModel` like every other engine operation.
//
// DETAILED: #2300 step S6. `setlists` is shown by `show(_:)` (`AppRootViewModel+SavedItems.swift`) and nothing else
// sets it. Every change below is one edit applied to the STORED set list (rule R1), so quick edits in a row all land;
// it is on disk before any request is made. With an account open the edit is marked and `AccountSyncWorker` sends it,
// one set list per request. With no one signed in the edit is kept as the device's own and never sent. The names that
// older screens call (`flushPendingSetlistOps`, `refreshSetlistsFromServer`) stay; each one is now "run the worker once".
import Foundation
import IHAPI
import IHModels
import IHPersistence

extension AppRootViewModel {
    /// Shows the saved set lists from the device, once per app run.
    ///
    /// ELI5: "What are my set lists?" Read from the device.
    public func loadSetlistsIfNeeded() async {
        guard !hasLoadedSetlistsFromCache else { return }
        hasLoadedSetlistsFromCache = true
        await refreshAccountState()
    }

    /// Sends what is waiting and reads the account's set lists. A no-op unless an account is open.
    ///
    /// ELI5: "Make the device and the account agree."
    public func refreshSetlistsFromServer() async {
        await syncAccount()
    }

    /// Creates a new, empty set list named `name` (a blank name becomes "Untitled", as the server does) at the front of
    /// `setlists`. If nothing can be edited yet (the account number is not known), the returned set list is not saved.
    ///
    /// ELI5: "Start a new set list."
    @discardableResult
    public func createSetlist(name: String) async -> Setlist {
        let trimmed = name.trimmingCharacters(in: .whitespacesAndNewlines)
        let setlist = Setlist(id: Setlist.makeId(), name: trimmed.isEmpty ? "Untitled" : trimmed)
        await applySetlistEdit(setlist.id) { _ in .save(setlist) }
        return setlist
    }

    /// Renames `setlistId`. A no-op if it is not known or `newName` is blank.
    ///
    /// ELI5: "Give this set list a new name."
    public func renameSetlist(_ setlistId: String, to newName: String) async {
        let trimmed = newName.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !trimmed.isEmpty else { return }
        await applySetlistEdit(setlistId) { current in
            guard var list = current else { return .unchanged }
            list.name = trimmed
            return .save(list)
        }
    }

    /// Deletes `setlistId`. A no-op if it is not known.
    ///
    /// ELI5: "Get rid of this set list."
    public func deleteSetlist(_ setlistId: String) async {
        await applySetlistEdit(setlistId) { current in current == nil ? .unchanged : .remove }
    }

    /// Adds `entry` to the end of `setlistId`. A no-op if the set list is not known or already holds that song.
    ///
    /// ELI5: "Add this song to that set list."
    public func addSong(_ entry: SetlistSongEntry, to setlistId: String) async {
        await applySetlistEdit(setlistId) { current in
            guard var list = current, !list.contains(entry.songId) else { return .unchanged }
            list.songs.append(entry)
            return .save(list)
        }
    }

    /// Removes every song matching `songId` from `setlistId`. A no-op if the set list or song is not there.
    ///
    /// ELI5: "Take this song out of that set list."
    public func removeSong(songId: SongID, from setlistId: String) async {
        await applySetlistEdit(setlistId) { current in
            guard var list = current, list.contains(songId) else { return .unchanged }
            list.songs.removeAll { $0.songId == songId }
            return .save(list)
        }
    }

    /// Reorders `setlistId`'s songs; the signature mirrors `Array.move(fromOffsets:toOffset:)` so `List.onMove` calls it directly.
    ///
    /// ELI5: "Drag this song to a new spot in the set list."
    public func moveSongs(in setlistId: String, fromOffsets: IndexSet, toOffset: Int) async {
        await applySetlistEdit(setlistId) { current in
            guard var list = current, let moved = Self.movedSongs(list.songs, fromOffsets: fromOffsets, toOffset: toOffset) else {
                return .unchanged
            }
            list.songs = moved
            return .save(list)
        }
    }

    /// The songs after a move, or nil when the move does not fit the list as it is now (a position that is not in the
    /// list). A drop position past either end is moved to the nearest end.
    nonisolated static func movedSongs(_ songs: [SetlistSongEntry], fromOffsets: IndexSet, toOffset: Int) -> [SetlistSongEntry]? {
        guard !fromOffsets.isEmpty, fromOffsets.allSatisfy({ $0 >= 0 && $0 < songs.count }) else { return nil }
        var result = songs
        result.move(fromOffsets: fromOffsets, toOffset: min(max(toOffset, 0), songs.count))
        return result
    }

    /// Publishes (or refreshes, if `existingShareId` is supplied) a public
    /// LIVE-linked share of `setlistId` — `SetlistDetailView`'s Share action
    /// calls this, then presents the result's `canonicalURL` via
    /// `ShareLink` (the owner's brief: "the app just shares the canonical
    /// link").
    ///
    /// ELI5: "Publish a public link to this setlist."
    ///
    /// - Throws: `SetlistNotFoundLocally` if `setlistId` isn't in `setlists`
    ///   (defensive — `SetlistDetailView` only ever calls this for a setlist
    ///   it's currently displaying, so this should be unreachable in
    ///   practice), or whatever `APIClient.shareSetlist(_:existingShareId:)`
    ///   itself throws (`.offline`/`.maintenance`/... — `SetlistDetailView`
    ///   maps these to user-facing copy via `APIError.userFacingMessage`,
    ///   the same convention every other network call in this package uses).
    public func shareSetlist(_ setlistId: String, existingShareId: String? = nil) async throws -> ShareSetlistResult {
        guard let setlist = setlists.first(where: { $0.id == setlistId }) else {
            throw SetlistNotFoundLocally(setlistId: setlistId)
        }
        return try await apiClient.shareSetlist(setlist, existingShareId: existingShareId)
    }

    /// Looks up a shared setlist by its public share id — a thin
    /// pass-through to `APIClient`, mirroring `songDetail(id:)`'s identical
    /// pattern in `AppRootViewModel+Catalog.swift`. Not yet wired to a
    /// dedicated "view someone else's shared setlist" screen (a future
    /// Universal Link handler's job, per this task's "note assumptions"
    /// scoping) — exposed here so the API call itself is reachable/testable
    /// today.
    ///
    /// ELI5: "Open a setlist someone shared with me."
    public func sharedSetlist(shareId: String) async throws -> SharedSetlist {
        try await apiClient.sharedSetlist(shareId: shareId)
    }

    /// Sends every marked set list. Kept under its old name for callers; it is one run of the worker.
    public func flushPendingSetlistOps() async {
        await syncAccount()
    }

    /// Saves `setlist` exactly as given (used by Undo and Duplicate, which hold a complete set list).
    func saveSetlistAsGiven(_ setlist: Setlist) async {
        await applySetlistEdit(setlist.id) { _ in .save(setlist) }
    }

    /// Removes the stored set list `setlistId` (the Undo time ran out, or a delete is being carried out).
    func removeStoredSetlist(_ setlistId: String, expectingOwner: SavedOwner? = nil) async {
        await applySetlistEdit(setlistId, expectingOwner: expectingOwner) { current in current == nil ? .unchanged : .remove }
    }
}

/// Thrown by `shareSetlist(_:existingShareId:)` when asked to share a
/// setlist id this device has no local record of — see that method's own
/// doc comment for why this should be practically unreachable.
struct SetlistNotFoundLocally: Error, CustomStringConvertible {
    let setlistId: String
    var description: String { "No local setlist with id \"\(setlistId)\"." }
}
