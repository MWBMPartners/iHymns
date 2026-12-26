// MergeAskStores.swift
// IHFeatures
//
// ELI5: Two tiny notebooks for the "ask before merging" question. One remembers WHOSE saved items this device holds
// (and that a question is still waiting). The other is the safe-keeping box where "Keep only on this device" puts items
// until sign-out gives them back.
//
// DETAILED: #2300 phase A6, the Apple twin of the web's `account-data-owner.js` and `merge-ask.js` (W8). Both live in
// `UserDefaults` (injectable for tests). The owner note holds only an account number and a flag. The safe-keeping box
// holds the device's own set lists and favourites exactly as they were, so nothing is lost; they come back, as this
// device's own, the moment the person signs out (the same as the web). There is at most one box: a second "keep" adds
// to it by id and never replaces what is there (never lose the only good copy). Neither store is a second queue: they
// hold no waiting changes, and sign-out counting (`prepareSignOut()`) is unchanged.
import Foundation
import IHModels

/// Remembers whose saved items this device holds, and whether the merge question is still open.
public struct DataOwnerStore: @unchecked Sendable {
    private let defaults: UserDefaults
    private let ownerKey = "ihDataOwnerUserId"
    private let askKey = "ihMergeAskPendingUserId"
    private let owedKey = "ihDecisionOwedAfterSignIn"

    public init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
    }

    /// The account the device's saved items were last agreed with, or nil (made before anyone signed in, or forgotten at sign-out).
    public var ownerId: Int? {
        defaults.object(forKey: ownerKey) == nil ? nil : defaults.integer(forKey: ownerKey)
    }

    /// The account the open question is for, or nil when no question is open.
    public var pendingAskUserId: Int? {
        defaults.object(forKey: askKey) == nil ? nil : defaults.integer(forKey: askKey)
    }

    public func setOwner(_ userId: Int) { defaults.set(userId, forKey: ownerKey) }
    public func setPendingAsk(_ userId: Int) { defaults.set(userId, forKey: askKey) }
    public func clearPendingAsk() { defaults.removeObject(forKey: askKey) }

    /// True from the start of a sign-in the person made by hand until the decision about the device's items is made.
    /// It is kept on the device so that a launch after the app closed in between treats the sign-in as a hand sign-in.
    public var decisionOwed: Bool { defaults.bool(forKey: owedKey) }
    public func setDecisionOwed() { defaults.set(true, forKey: owedKey) }
    public func clearDecisionOwed() { defaults.removeObject(forKey: owedKey) }

    /// Forgets all three notes (sign-out).
    public func clearAll() {
        defaults.removeObject(forKey: ownerKey)
        defaults.removeObject(forKey: askKey)
        defaults.removeObject(forKey: owedKey)
    }
}

/// What "Keep only on this device" puts aside.
public struct SetAsideItems: Codable, Equatable, Sendable {
    public var setlists: [Setlist]
    public var favorites: [FavoriteSong]
    public var isEmpty: Bool { setlists.isEmpty && favorites.isEmpty }

    public init(setlists: [Setlist] = [], favorites: [FavoriteSong] = []) {
        self.setlists = setlists
        self.favorites = favorites
    }

    /// `self` plus `other`, matched by id (an item already here is kept, never replaced).
    public func adding(_ other: SetAsideItems) -> SetAsideItems {
        var lists = setlists
        for list in other.setlists where !lists.contains(where: { $0.id == list.id }) { lists.append(list) }
        var favs = favorites
        for fav in other.favorites where !favs.contains(where: { $0.songId == fav.songId }) { favs.append(fav) }
        return SetAsideItems(setlists: lists, favorites: favs)
    }
}

/// The safe-keeping box.
public struct SetAsideStore: @unchecked Sendable {
    private let defaults: UserDefaults
    private let key = "ihSetAsideItems"

    public init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
    }

    /// What is in the box (empty when nothing, or when the stored value cannot be read).
    public func load() -> SetAsideItems {
        guard let data = defaults.data(forKey: key), let items = try? JSONDecoder().decode(SetAsideItems.self, from: data) else {
            return SetAsideItems()
        }
        return items
    }

    /// Puts `items` in the box, joined to anything already there. Returns true only when what was written reads back the same.
    @discardableResult
    public func add(_ items: SetAsideItems) -> Bool {
        let joined = load().adding(items)
        guard let data = try? JSONEncoder().encode(joined) else { return false }
        defaults.set(data, forKey: key)
        return load() == joined
    }

    /// Empties the box (after the items have been handed back).
    public func clear() { defaults.removeObject(forKey: key) }
}
