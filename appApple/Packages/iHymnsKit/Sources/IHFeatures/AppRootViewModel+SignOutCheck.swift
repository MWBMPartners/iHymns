// AppRootViewModel+SignOutCheck.swift
// IHFeatures
//
// ELI5: Before the app signs you out and forgets your favourites, set lists and
// settings on this device, it first tries to send anything still waiting, and
// if some changes could not be sent it asks you instead of silently losing them.
//
// DETAILED: PR 3b step I5 (#2180), the Apple twin of the web's guarded sign-out
// (rule #54 in `.claude/CLAUDE.md`). Signing out clears the personal data
// cached here (`resetLocalUserState()`), so a change that never reached the
// account would be lost for good. Always (decision D-061, B1: no longer tied to
// the site's `app_status.profileSync` switch), `prepareSignOut()` first SENDS what is waiting
// (favourite and set-list changes queued while offline, and the shared
// settings), then COUNTS what is still unsent. If anything is left,
// `signOut(discardUnsent:)` throws `SignOutBlockedByUnsentChanges` instead of
// clearing, and the Account screen asks (Try again, up to three times, / Sign
// out anyway / Cancel, which stays signed in). Only an explicit
// `discardUnsent: true` skips the question, so no screen can forget to ask.
// Every queue that exists is counted: `tests/test-apple-sign-out-guard.js`
// derives the list of queues from the offline store and fails if a new one is
// not counted here (a typed list of "what to count" is the thing that drifts).
import Foundation
import IHModels

/// How many changes have not reached the account, by kind.
///
/// ELI5: "Not sent yet: 2 favourites, 1 set list, 0 settings."
public struct UnsentChanges: Sendable, Equatable {
    public let favourites: Int
    public let setlists: Int
    public let settings: Int
    /// True when a queue could not be read (the offline store failed), so the real number is UNKNOWN.
    /// An unknown count is treated as "ask the person", never as "nothing waiting".
    public let couldNotCount: Bool

    public init(favourites: Int, setlists: Int, settings: Int, couldNotCount: Bool = false) {
        self.favourites = favourites
        self.setlists = setlists
        self.settings = settings
        self.couldNotCount = couldNotCount
    }

    public var total: Int { favourites + setlists + settings }

    /// Should sign-out stop and ask? Yes when something is waiting, or when we cannot tell.
    public var needsAsking: Bool { total > 0 || couldNotCount }

    public static let none = UnsentChanges(favourites: 0, setlists: 0, settings: 0)
}

/// Thrown by `signOut(discardUnsent:)` / `signOutEverywhere(discardUnsent:)` when some changes
/// could not be sent first. Nothing was cleared and the person is still signed in.
///
/// ELI5: "Wait: some of your changes have not been saved to your account."
public struct SignOutBlockedByUnsentChanges: Error, Equatable {
    public let unsent: UnsentChanges
}

extension AppRootViewModel {
    /// Sends what is waiting, then counts what is still unsent (a queue that cannot be read sets `couldNotCount`). `.none` only when signed out.
    ///
    /// ELI5: "Try to save everything first. What could not be saved?"
    public func prepareSignOut() async -> UnsentChanges {
        // A delete is already saved as a waiting change of its own account (D-065 rule A), so it is counted and sent
        // like any other. Only the offer to undo it ends here, after a save still running has finished.
        await waitForSetlistDeleteSaves()
        endSetlistUndoOffers()
        // Decision D-061 (B1): signing out ALWAYS asks when anything is unsent, whether or not the site has the newer
        // account sync switched on. Only "not signed in" has nothing to ask about.
        guard await isSignedInNow() else { return .none }
        // A run that is already going is waited for (with its repeat) and then a fresh one goes, so the count below
        // is never taken while a send is still on its way.
        if let result = await syncAccount(), result.ending == .alreadyRunning {
            await syncMonitor.worker?.waitUntilIdle()
            await syncAccount()
        }
        // A settings run that is already going is waited for (at most three times) and then a fresh one goes, so a change made
        // while it was running is sent before the count. The count itself compares the device with the notebook, so a
        // change that could not be sent (busy, paused, offline, failed) is still counted and asked about.
        for _ in 0..<3 {
            guard await runProfileSettingsSync() == .busy else { break }
            await profileSync.waitUntilIdle()
        }
        // The counting is `countUnsentChanges()` (`AppRootViewModel+SyncStatus.swift`), the one function the sync status
        // line uses too. A queue that cannot be read is "unknown", not "zero" (`couldNotCount`).
        return await countUnsentChanges()
    }

    /// Throws `SignOutBlockedByUnsentChanges` when there is unsent data and the caller did not say to discard it.
    func ensureNothingUnsent(discardUnsent: Bool) async throws {
        guard !discardUnsent else { return }
        let unsent = await prepareSignOut()
        if unsent.needsAsking { throw SignOutBlockedByUnsentChanges(unsent: unsent) }
    }
}

/// What the person agreed to give up by choosing "Sign out anyway", fixed before the sign-out request is made.
/// A change made after that is not in it, so the clear-out keeps it.
struct SignOutAgreement: Sendable, Equatable {
    /// Marks of the waiting favourites and set lists. Empty when nothing was agreed or the marks could not be read, so
    /// a failed read never clears anything.
    let marks: Set<String>
    /// The waiting settings changes the person agreed to give up, matched by setting, action and value. Empty means
    /// nothing was agreed.
    let settings: [ProfileAgreedChange]
}

extension AppRootViewModel {
    /// Reads what the person agreed to give up, now, before the sign-out request is made. Without the choice nothing was
    /// agreed, so every waiting change is kept. When the marks cannot be read nothing is agreed either: unknown never
    /// means "everything goes".
    func marksAgreedToDiscard(discardUnsent: Bool) async -> SignOutAgreement {
        guard discardUnsent else { return SignOutAgreement(marks: [], settings: []) }
        var marks = Set<String>()
        // The waiting changes cannot be read, so nothing at all is agreed: no mark, no waiting delete and no settings change.
        let keepEverything = SignOutAgreement(marks: [], settings: [])
        do {
            if let open = try await offlineStore.openAccount() { marks = try await offlineStore.unsentChangeMarks(owner: open.owner) }
        } catch {
            return keepEverything
        }
        let settings = profileSync.unsentChanges(userId: currentUser?.id, scanDevice: appStatus?.profileSync != false)
        return SignOutAgreement(marks: marks, settings: settings)
    }
}
