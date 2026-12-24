// RecentlyProjectedStore.swift
// IHFeatures
//
// ELI5: A tiny notebook on THIS TV of which songs were put on its screen lately. It writes down song
// numbers and the time, never titles, so a song that later becomes hidden simply stops appearing.
//
// DETAILED: H1 (#2343, plan section H1). At most 20 entries, newest first, a repeat moves to the front.
// Titles are looked up when Home is drawn, through the catalogue the server already filtered for this
// reader (rule #57). Cleared on sign-in, sign-out and scope change by `TVHomeViewModel`.
import Foundation
import IHModels

/// One song shown on this TV: its id and when. Deliberately has no title field.
public struct RecentlyProjectedEntry: Sendable, Hashable, Codable {
    public let songId: SongID
    public let at: Date

    public init(songId: SongID, at: Date = Date()) {
        self.songId = songId
        self.at = at
    }
}

/// `@unchecked Sendable` for the same reason `RecentlyViewedStore` is: `UserDefaults` is thread-safe.
public struct RecentlyProjectedStore: @unchecked Sendable {
    public static let defaultLimit = 20
    private let defaults: UserDefaults
    private let key: String
    private let limit: Int

    public init(defaults: UserDefaults = .standard, key: String = "app.ihymns.tv.recentlyProjected", limit: Int = RecentlyProjectedStore.defaultLimit) {
        self.defaults = defaults
        self.key = key
        self.limit = max(1, limit)
    }

    public func load() -> [RecentlyProjectedEntry] {
        guard let data = defaults.data(forKey: key),
              let entries = try? JSONDecoder().decode([RecentlyProjectedEntry].self, from: data) else { return [] }
        return entries
    }

    public func record(_ songId: SongID, at date: Date = Date()) {
        var entries = load().filter { $0.songId != songId }
        entries.insert(RecentlyProjectedEntry(songId: songId, at: date), at: 0)
        save(Array(entries.prefix(limit)))
    }

    public func clear() {
        defaults.removeObject(forKey: key)
    }

    private func save(_ entries: [RecentlyProjectedEntry]) {
        if let data = try? JSONEncoder().encode(entries) { defaults.set(data, forKey: key) }
    }
}
