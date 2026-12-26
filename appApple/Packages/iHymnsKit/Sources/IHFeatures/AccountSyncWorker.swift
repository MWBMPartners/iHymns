// AccountSyncWorker.swift
// IHFeatures
//
// ELI5: The one helper that sends the device's unsent favourites to the account, one request at a
// time, then reads the account's full list. It never decides what is saved: it asks the store to apply each answer.
//
// DETAILED: #2300 plan rules R3 to R5 and R10. Nothing uses it yet (step S6 switches the screens over). Favourite
// removals go one by one, additions in groups of at most 500, set lists one per request. A request made while the
// worker is running means "go round once more". Every answer is applied by `OfflineStore.apply…Answer`, which checks
// the account is still the open one. A refusal that belongs to one list (for example one that is too large) is
// recorded and the others still go; saving paused stops the sends but reading goes on.
import Foundation
import IHAPI
import IHModels
import IHPersistence

/// The requests the worker makes. `APIClientAccountTransport` is the real one; tests use a pretend one.
public protocol AccountSyncTransport: Sendable {
    func addFavorites(_ entries: [FavoriteEntry]) async throws -> FavoritesSyncOutcome
    func removeFavorite(_ songId: SongID) async throws
    func readFavorites() async throws -> [FavoriteEntry]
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
    private var running = false
    private var goAgain = false

    public init(
        store: OfflineStore,
        transport: any AccountSyncTransport,
        now: @escaping @Sendable () -> Date = { Date() },
        onSnapshot: @escaping @Sendable (SavedItemsSnapshot) async -> Void = { _ in }
    ) {
        self.store = store
        self.transport = transport
        self.now = now
        self.onSnapshot = onSnapshot
    }

    /// Starts a run for `account`. While one is running this only asks it to go round once more.
    public func run(account: AccountOnDevice) async -> AccountSyncRunResult {
        if running {
            goAgain = true
            return AccountSyncRunResult(ending: .alreadyRunning, snapshot: nil, refusedLists: [:])
        }
        running = true
        defer { running = false }
        var result: AccountSyncRunResult
        repeat {
            goAgain = false
            result = await once(account)
        } while goAgain && result.ending == .finished
        return result
    }

    // MARK: - One trip round

    private struct Stop: Error { let ending: AccountSyncRunResult.Ending }

    private func once(_ account: AccountOnDevice) async -> AccountSyncRunResult {
        let refused: [String: AccountRefusal] = [:]
        var latest: SavedItemsSnapshot?
        var paused = false
        do {
            // Sends. Saving paused stops them, but reading below still goes on.
            do {
                try await sendFavorites(account, record: { latest = $0 })
            } catch let stop as Stop where stop.ending == .paused {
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

    // MARK: - Reading (R7)

    private func read(_ account: AccountOnDevice, record: (SavedItemsSnapshot) -> Void) async throws {
        let favorites = try await transportCall { try await self.transport.readFavorites() }
        try await settle(try await store.applyFavoritesRead(openId: account.openId, account: favorites, now: now()), record: record)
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
