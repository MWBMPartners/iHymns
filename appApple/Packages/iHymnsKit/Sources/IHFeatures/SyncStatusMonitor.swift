// SyncStatusMonitor.swift
// IHFeatures
//
// ELI5: The small notebook that remembers how the last attempt to reach the account went, how many changes are still
// waiting, and whether the "add this device's items to your account?" question is open.
//
// DETAILED: #2300 phase A6. `AppRootViewModel` holds ONE of these as a stored property (an extension cannot add one;
// the file is at the repo's 400-line budget, so everything else about it lives in `+SyncStatus` and `+MergeAsk`). It
// holds state only. It sends nothing and queues nothing: the one queue is the offline store's (set-list and favourite
// operations) plus the shared-settings outbox, and `waiting` is only a COUNT of them, taken by
// `AppRootViewModel.countUnsentChanges()`, the same count sign-out uses (rule #54). `refused` is the "saving is paused"
// flag set by a refused write (409 plus `account_writes_off_here`); an `app_status` read that was started BEFORE the
// latest refusal cannot clear it (`refusalSeq`), because it may be older than the refusal.
import Foundation
import IHModels
import IHPersistence

/// The open question: "This device has 2 set lists that aren't in your account. Add them?"
public struct MergeQuestion: Equatable, Sendable, Identifiable {
    public let userId: Int
    public let favorites: Int
    public let setlists: Int
    public var id: Int { userId }
    public var message: String { MergeAskRules.message(favorites: favorites, setlists: setlists) }
}

/// The two answers. Closing the question counts as `keepOnDevice`: it sends nothing and loses nothing.
public enum MergeChoice: Sendable, Equatable {
    case add
    case keepOnDevice
}

/// The words of the question (the web's, D-035 / D-036) and how it is decided. Pure.
public enum MergeAskRules {
    public static let title = "Add this device's items to your account?"
    public static let detail = "If you keep them only on this device, they are not sent anywhere. They stay on this device, and you can add them to your account later from the Account screen."
    public static let addLabel = "Add to My Account"
    public static let keepLabel = "Keep Only on This Device"
    public static let addHint = "Sends this device's items to your account, next to what is already there. Nothing is removed."
    public static let keepHint = "Keeps this device's items only on this device. They are not sent anywhere. You can add them later from the Account screen."

    /// "This device has 2 favourites and 1 set list that aren't in your account. Add them?" ('' when there is nothing).
    public static func message(favorites: Int, setlists: Int) -> String {
        var parts: [String] = []
        if favorites > 0 { parts.append("\(favorites) \(favorites == 1 ? "favourite" : "favourites")") }
        if setlists > 0 { parts.append("\(setlists) \(setlists == 1 ? "set list" : "set lists")") }
        guard !parts.isEmpty else { return "" }
        let total = favorites + setlists
        let list = parts.count == 1 ? parts[0] : parts.dropLast().joined(separator: ", ") + " and " + parts[parts.count - 1]
        return "This device has \(list) that \(total == 1 ? "isn't" : "aren't") in your account. Add \(total == 1 ? "it" : "them")?"
    }

    /// Should this sign-in ask? Pure, so a test can run the whole table. Only a sign-in the person made by hand asks, and
    /// only when this device holds items of its own. A start-up sign-in never asks (the "N items only on this device" row
    /// on the Account screen is there for later).
    public static func mustAsk(interactive: Bool, favorites: Int, setlists: Int) -> Bool {
        interactive && favorites + setlists > 0
    }

    /// The row on the Account screen: "3 items only on this device" ('' when there are none).
    public static func deviceOnlyRowText(count: Int) -> String {
        count > 0 ? "\(count) \(count == 1 ? "item" : "items") only on this device" : ""
    }

    public static let deviceOnlyRowHint = "Adds the items kept only on this device to your account, next to what is already there."
}

@MainActor
@Observable
public final class SyncStatusMonitor {
    public internal(set) var lastSuccessAt: Date?
    public internal(set) var failure: SyncFailureKind?
    public internal(set) var refused = false
    public internal(set) var waiting = 0
    public internal(set) var mergeQuestion: MergeQuestion?
    /// True right after a sign-in that cancelled a waiting 30-day deletion: the welcome-back message is showing (#2300 A7).
    public internal(set) var deletionCancelledNotice = false
    /// True while a Retry / Check Again is running (the button shows it and is not pressed twice).
    public internal(set) var isRetrying = false

    /// True from the moment an answer to the question is pressed until the decision is complete (nothing is sent meanwhile).
    @ObservationIgnored var isAnswering = false
    /// The answer that was pressed first; any other answer arriving while it is being carried out is ignored.
    @ObservationIgnored var claimedChoice: MergeChoice?
    @ObservationIgnored var answerRunning = false
    /// True while who is signed in could not be read at sign-in, so whose items the device holds is not known yet.
    /// Nothing about saved items is sent or replaced until it is read and the decision made.
    public internal(set) var ownerUnknown = false
    /// True from the start of a sign-in until the decision about the device's items is made (it ends by itself in
    /// `decideAfterSignIn` and at sign-out). Nothing is sent and nothing is replaced from the account meanwhile.
    @ObservationIgnored var isDeciding = false
    /// Whether the sign-in that left the owner unknown was one the person just made (decides whether to ask).
    @ObservationIgnored var unknownOwnerWasInteractive = false
    @ObservationIgnored var refusalSeq = 0
    /// Raised each time the device's per-person data is cleared (sign-out, account deletion). A reply from the account
    /// that was asked for under an earlier number is not written to the device.
    @ObservationIgnored var sessionNumber = 0
    /// The latest favourite change made for each song. A send only removes the song's queued entry if no later change
    /// to that song has been made since the send began.
    @ObservationIgnored var favoriteSeq: [SongID: Int] = [:]
    /// Never reset, so a number is never handed out twice.
    @ObservationIgnored private var favoriteSeqClock = 0
    /// The latest change made to each set list, as a number that only goes up. A send reads these when it starts; when its
    /// reply arrives, a list whose number moved on has a newer change waiting, so its queued entry stays and the account's
    /// lists do not replace the device's.
    @ObservationIgnored var setlistSeq: [String: Int] = [:]
    /// Moves on with every set-list change and is never reset, so the same number is never handed out twice.
    @ObservationIgnored private(set) var setlistSeqClock = 0
    /// The set-list send that is running now (a chain of sends: only one request is out at a time).
    @ObservationIgnored var setlistSendTask: Task<Bool, Never>?
    /// True when a change was made while a send was running, so one more send follows.
    @ObservationIgnored var setlistSendWanted = false
    @ObservationIgnored var lastStatusReadAt: Date?
    @ObservationIgnored var owner = DataOwnerStore()
    @ObservationIgnored var setAside = SetAsideStore()

    // MARK: Saved items (#2300 S6): the one place the screen's favourites and set lists come from.
    /// Which of the three states applies (plan section 2.3). Worked out by `AppRootViewModel.refreshAccountState()`.
    @ObservationIgnored var accountState: AccountSyncState = .noAccount
    /// Whose items the screen shows now. `nil` while connecting (nothing is shown).
    @ObservationIgnored var savedOwner: SavedOwner?
    /// The number of the newest snapshot shown. `show(_:)` ignores an older one.
    @ObservationIgnored var savedNumber = 0
    /// How many items are kept only on this device (for the "N items only on this device" row, step S7).
    public internal(set) var deviceOnlyCount = 0
    /// Set lists the account refused for their own reason on the latest complete worker run, by id. Rebuilt from every
    /// complete run, never stored: the next run finds out again (plan section 4, "Not saved").
    public internal(set) var notSavedSetlists: Set<String> = []
    /// True while the person is signed in but the account number is not known yet. Nothing can be edited or sent.
    public internal(set) var isConnecting = false
    /// The one worker for the open account, and the opening it belongs to.
    @ObservationIgnored var worker: AccountSyncWorker?
    @ObservationIgnored var workerOpenId: String?

    public init() {}

    /// True while the question is open or the owner is not known: saved items are neither sent nor replaced.
    var decisionOpen: Bool { mergeQuestion != nil || ownerUnknown || isDeciding }

    /// True while the device's items have no decided owner: the question is open (or was open before a restart), or who
    /// is signed in is unknown and the items were never claimed. Sign-out sets these items aside and counts them.
    var deviceItemsUndecided: Bool {
        mergeQuestion != nil || (ownerUnknown && owner.ownerId == nil) || (isDeciding && owner.ownerId == nil)
            || owner.pendingAskUserId != nil || owner.decisionOwed
    }

    /// Records a new favourite change for `songId` and returns its number.
    @discardableResult
    func nextFavoriteSeq(_ songId: SongID) -> Int {
        favoriteSeqClock += 1
        favoriteSeq[songId] = favoriteSeqClock
        return favoriteSeqClock
    }

    /// Records a new change for the set list `id`.
    func noteSetlistChange(_ id: String) {
        setlistSeqClock += 1
        setlistSeq[id] = setlistSeqClock
    }

    /// Called when the device's per-person data is cleared.
    func startNewSession() {
        sessionNumber += 1
        favoriteSeq = [:]
        setlistSeq = [:]
    }

    func setOwnerUnknown(_ unknown: Bool, interactive: Bool = false) {
        ownerUnknown = unknown
        if unknown { unknownOwnerWasInteractive = interactive }
    }

    /// Clears the question (it belonged to the session that just ended).
    func closeQuestion() {
        mergeQuestion = nil
        claimedChoice = nil
        isAnswering = false
    }

    func noteSuccess(now: Date = Date()) {
        lastSuccessAt = now
        failure = nil
        refused = false
    }

    func noteFailure(_ error: Error) {
        let kind = SyncFailureKind(error)
        if kind == .paused {
            refused = true
            refusalSeq += 1
        } else {
            failure = kind
        }
    }

    /// The site answered a send without saving it (saving is paused there): same effect as a refused write.
    func notePaused() {
        refused = true
        refusalSeq += 1
    }

    /// An `app_status` answer. Only an explicit true or false changes what is known; a missing flag changes nothing.
    /// An answer asked before the latest refusal (`seqAtStart` differs) cannot clear that refusal.
    func noteSavingAllowed(_ allowed: Bool?, seqAtStart: Int) {
        if allowed == true, seqAtStart == refusalSeq { refused = false }
    }
}
