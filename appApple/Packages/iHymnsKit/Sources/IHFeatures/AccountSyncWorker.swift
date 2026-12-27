// AccountSyncWorker.swift
// IHFeatures
//
// ELI5: The one helper that sends the device's unsent favourites and set lists to the account, one request at a
// time, then reads the account's full lists. It never decides what is saved: it asks the store to apply each answer.
//
// DETAILED: #2300 plan rules R3 to R5 and R10. Favourite
// removals go one by one, additions in groups of at most 500, set lists one per request. A request made while the
// worker is running means "go round once more". Every answer is applied by `OfflineStore.apply…Answer`, which checks
// the account is still the open one. A refusal that belongs to one list (for example one that is too large) is
// recorded and the others still go; saving paused stops the sends but reading goes on.
import Foundation
import IHAPI
import IHModels
import IHPersistence

/// The six requests the worker makes. `APIClientAccountTransport` is the real one; tests use a pretend one.
public protocol AccountSyncTransport: Sendable {
    func addFavorites(_ entries: [FavoriteEntry]) async throws -> FavoritesSyncOutcome
    func removeFavorite(_ songId: SongID) async throws
    func readFavorites() async throws -> [FavoriteEntry]
    func sendSetlist(_ setlist: Setlist, accountUpdatedAt: String, ageSeconds: Int) async throws -> SetlistSyncResult
    func removeSetlist(id: String, accountUpdatedAt: String) async throws -> SetlistSyncResult
    func readSetlists() async throws -> [Setlist]
}

/// The real transport: every request is tied to the sign-in that was in place when it was made.
public struct APIClientAccountTransport: AccountSyncTransport {
    private let client: APIClient
    private let signIn: APIClient.SignIn

    public init(client: APIClient, signIn: APIClient.SignIn) {
        self.client = client
        self.signIn = signIn
    }

    public func addFavorites(_ entries: [FavoriteEntry]) async throws -> FavoritesSyncOutcome {
        try await client.favoritesSyncOutcome(mode: .merge, favorites: entries, signedInAs: signIn)
    }

    public func removeFavorite(_ songId: SongID) async throws { try await client.favoritesRemove(songId: songId, signedInAs: signIn) }

    public func readFavorites() async throws -> [FavoriteEntry] { try await client.favorites(signedInAs: signIn) }

    public func sendSetlist(_ setlist: Setlist, accountUpdatedAt: String, ageSeconds: Int) async throws -> SetlistSyncResult {
        try await client.sendSetlist(setlist, accountUpdatedAt: accountUpdatedAt, ageSeconds: ageSeconds, signedInAs: signIn)
    }

    public func removeSetlist(id: String, accountUpdatedAt: String) async throws -> SetlistSyncResult {
        try await client.removeSetlist(id: id, accountUpdatedAt: accountUpdatedAt, signedInAs: signIn)
    }

    public func readSetlists() async throws -> [Setlist] { try await client.userSetlists(signedInAs: signIn) }
}

/// How one run ended.
public struct AccountSyncRunResult: Sendable, Equatable {
    public enum Ending: Sendable, Equatable {
        /// Everything that could be sent was sent and the account's lists were read.
        case finished
        /// Saving is paused: marks stay, the account's lists were still read.
        case paused
        /// A different person is signed in (or none): the run stopped without writing anything more.
        case signInChanged
        /// A request failed (offline, server fault): the rest waits for the next run.
        case failed(AccountRefusal)
        /// Another run was already going; it will go round once more.
        case alreadyRunning
    }

    public let ending: Ending
    /// The latest picture the store returned.
    public let snapshot: SavedItemsSnapshot?
    /// Set lists the account refused for their own reason (for example too large), by id. They stay on the device, marked.
    public let refusedLists: [String: AccountRefusal]
}

public actor AccountSyncWorker {
    private let store: OfflineStore
    private let transport: any AccountSyncTransport
    private let now: @Sendable () -> Date
    private let onSnapshot: @Sendable (SavedItemsSnapshot) async -> Void
    private let held: @Sendable () async -> Set<String>
    private var running = false
    private var goAgain = false
    private var idleWaiters: [CheckedContinuation<Void, Never>] = []

    public init(
        store: OfflineStore,
        transport: any AccountSyncTransport,
        now: @escaping @Sendable () -> Date = { Date() },
        onSnapshot: @escaping @Sendable (SavedItemsSnapshot) async -> Void = { _ in },
        heldBack: @escaping @Sendable () async -> Set<String> = { [] }
    ) {
        self.store = store
        self.transport = transport
        self.now = now
        self.onSnapshot = onSnapshot
        held = heldBack
    }

    /// Starts a run for `account`. While one is running this only asks it to go round once more. With
    /// `sending: false` (saving is paused on the site) nothing is sent, but the account's lists are still read.
    public func run(account: AccountOnDevice, sending: Bool = true) async -> AccountSyncRunResult {
        if running {
            goAgain = true
            return AccountSyncRunResult(ending: .alreadyRunning, snapshot: nil, refusedLists: [:])
        }
        running = true
        defer {
            running = false
            let waiting = idleWaiters
            idleWaiters = []
            for waiter in waiting { waiter.resume() }
        }
        var result: AccountSyncRunResult
        repeat {
            goAgain = false
            result = await once(account, sending: sending)
        } while goAgain && result.ending == .finished
        return result
    }

    /// Returns once no run is going, including the repeat a request made during a run asks for.
    public func waitUntilIdle() async {
        while running { await withCheckedContinuation { idleWaiters.append($0) } }
    }

    // MARK: - One trip round

    private struct Stop: Error { let ending: AccountSyncRunResult.Ending }

    private func once(_ account: AccountOnDevice, sending: Bool) async -> AccountSyncRunResult {
        var refused: [String: AccountRefusal] = [:]
        var latest: SavedItemsSnapshot?
        var paused = false
        do {
            // Sends. Saving paused stops them, but reading below still goes on.
            if sending {
                do {
                    try await sendFavorites(account, record: { latest = $0 })
                    try await sendSetlists(account, refused: &refused, record: { latest = $0 })
                } catch let stop as Stop where stop.ending == .paused {
                    paused = true
                }
            } else {
                paused = true
            }
            try await read(account, record: { latest = $0 })
        } catch let stop as Stop {
            return AccountSyncRunResult(ending: stop.ending, snapshot: latest, refusedLists: refused)
        } catch {
            return AccountSyncRunResult(ending: Self.ending(for: error), snapshot: latest, refusedLists: refused)
        }
        return AccountSyncRunResult(ending: paused ? .paused : .finished, snapshot: latest, refusedLists: refused)
    }

    private static func ending(for error: Error) -> AccountSyncRunResult.Ending {
        if case APIError.notSignedIn = error { return .signInChanged }
        let refusal = AccountRefusal(error)
        return refusal.isSavingPaused ? .paused : .failed(refusal)
    }

    /// Turns an apply result into "carry on" or a stop.
    private func settle(_ result: ApplyResult, record: (SavedItemsSnapshot) -> Void) async throws {
        if let snapshot = result.snapshot {
            record(snapshot)
            await onSnapshot(snapshot)
        }
        switch result.status {
        case .stale: throw Stop(ending: .signInChanged)
        case .paused: throw Stop(ending: .paused)
        case .applied, .notSaved: break
        }
    }

    // MARK: - Favourites (R5)

    private func sendFavorites(_ account: AccountOnDevice, record: (SavedItemsSnapshot) -> Void) async throws {
        let marked = try await store.savedFavoriteRows(owner: account.owner).filter(\.isMarked)
        for row in marked where row.isRemoved {
            let change = SentChange(itemId: row.favorite.songId.rawValue, changeId: row.changeId)
            try await transportCall { try await self.transport.removeFavorite(row.favorite.songId) }
            try await settle(try await store.applyFavoriteRemovalAnswer(openId: account.openId, sent: change), record: record)
        }
        let additions = marked.filter { !$0.isRemoved }
        var start = 0
        while start < additions.count {
            let group = Array(additions[start..<min(start + FavoritesSyncOutcome.requestLimit, additions.count)])
            start += group.count
            let outcome = try await transportCall { try await self.transport.addFavorites(group.map { $0.favorite.asEntry }) }
            let sent = group.map { SentChange(itemId: $0.favorite.songId.rawValue, changeId: $0.changeId) }
            try await settle(
                try await store.applyFavoriteAddAnswer(
                    openId: account.openId, sent: sent, account: outcome.favorites, readOnly: outcome.readOnly, truncated: outcome.truncated
                ),
                record: record
            )
        }
    }

    // MARK: - Set lists (R4)

    private func sendSetlists(
        _ account: AccountOnDevice, refused: inout [String: AccountRefusal], record: (SavedItemsSnapshot) -> Void
    ) async throws {
        // Rows first, then (just before each removal is sent) the held list and whether the removal still stands.
        // A removal in the rows is either held (its Undo offer is open), or its offer is over: undone, which the
        // still-removed check sees, or final. A new delete of the same list has a new mark.
        let marked = try await store.savedSetlistRows(owner: account.owner).filter(\.isMarked)
            .sorted { $0.editedAt < $1.editedAt }
        for row in marked {
            let id = row.setlist.id
            if await held().contains(id) { continue }
            if row.isRemoved,
               try await !store.isStillRemoved(owner: account.owner, setlistId: id, changeId: row.changeId) { continue }
            do {
                if row.isRemoved {
                    let result = try await transportCall {
                        try await self.transport.removeSetlist(id: id, accountUpdatedAt: row.accountUpdatedAt)
                    }
                    let change = SentChange(itemId: id, changeId: row.changeId)
                    try await settle(try await store.applySetlistRemovalAnswer(openId: account.openId, sent: change, result: result), record: record)
                } else {
                    let age = Int(max(0, now().timeIntervalSince(row.editedAt)))
                    let result = try await transportCall {
                        try await self.transport.sendSetlist(row.setlist, accountUpdatedAt: row.accountUpdatedAt, ageSeconds: age)
                    }
                    let sent = SentSetlist(setlist: row.setlist, changeId: row.changeId)
                    try await settle(try await store.applySetlistSendAnswer(openId: account.openId, sent: sent, result: result, now: now()), record: record)
                }
            } catch let stop as Stop {
                throw stop
            } catch {
                // One list the account refuses for its own reason (too large) does not stop the others.
                let refusal = AccountRefusal(error)
                guard refusal.status == 413 else { throw error }
                refused[id] = refusal
            }
        }
    }

    // MARK: - Reading (R7)

    private func read(_ account: AccountOnDevice, record: (SavedItemsSnapshot) -> Void) async throws {
        let favorites = try await transportCall { try await self.transport.readFavorites() }
        try await settle(try await store.applyFavoritesRead(openId: account.openId, account: favorites, now: now()), record: record)
        let setlists = try await transportCall { try await self.transport.readSetlists() }
        try await settle(try await store.applySetlistsRead(openId: account.openId, account: setlists, now: now()), record: record)
    }

    /// Runs one request, turning "not signed in" and "saving paused" into stops.
    private func transportCall<T>(_ call: () async throws -> T) async throws -> T {
        do { return try await call() } catch {
            let ending = Self.ending(for: error)
            if case .failed = ending { throw error }
            throw Stop(ending: ending)
        }
    }
}
