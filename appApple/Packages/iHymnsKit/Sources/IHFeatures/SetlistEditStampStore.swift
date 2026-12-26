// SetlistEditStampStore.swift
// IHFeatures
//
// ELI5: A tiny notebook that remembers WHEN each set list was last changed on THIS device, so the next sync can
// tell the server "I changed this one 40 seconds ago". The server then keeps whichever change is really newest.
//
// DETAILED: #2300 phase A5, the Apple twin of the web's `_stampEditedAt` (W6). The notebook holds a wall-clock
// time per set list id, but the time never leaves the device as it is: `ages(now:)` turns it into "seconds
// ago" (`ageSeconds`), which the server subtracts from its OWN clock, so a wrong clock on this device cannot
// make an old edit look new. A negative age (a clock set back) counts as 0. A set list with no entry is sent
// with no age, and the server then keeps the account copy, exactly as before. It is not a secret and holds no
// content, only ids and times. It lives in `UserDefaults` (injectable for tests), is cleared on sign-out, and
// is never sent anywhere except as the age.
import Foundation

/// Persists "last changed on this device" per set list id.
public struct SetlistEditStampStore: @unchecked Sendable {
    private let defaults: UserDefaults
    private let key: String

    public init(defaults: UserDefaults = .standard, key: String = "ihSetlistEditStamps") {
        self.defaults = defaults
        self.key = key
    }

    private func read() -> [String: Double] {
        (defaults.dictionary(forKey: key) as? [String: Double]) ?? [:]
    }

    /// Notes that `setlistId` was changed on this device at `now`.
    public func touch(_ setlistId: String, now: Date = Date()) {
        var all = read()
        all[setlistId] = now.timeIntervalSince1970
        defaults.set(all, forKey: key)
    }

    /// The recorded change time, if any.
    public func stamp(for setlistId: String) -> Date? {
        read()[setlistId].map { Date(timeIntervalSince1970: $0) }
    }

    /// "Changed N seconds ago" for each of `setlistIds` that has a note. Never negative.
    public func ages(for setlistIds: [String], now: Date = Date()) -> [String: Int] {
        let all = read()
        var out: [String: Int] = [:]
        for id in setlistIds {
            guard let seconds = all[id] else { continue }
            out[id] = max(0, Int((now.timeIntervalSince1970 - seconds).rounded()))
        }
        return out
    }

    /// Forgets the notes for `setlistIds`, but only those not changed again since `snapshot` was taken
    /// (a change made while a sync was in flight must keep its note).
    public func forget(_ setlistIds: [String], unchangedSince snapshot: [String: Double]) {
        var all = read()
        for id in setlistIds where all[id] == snapshot[id] { all.removeValue(forKey: id) }
        defaults.set(all, forKey: key)
    }

    /// The raw notes, for `forget(_:unchangedSince:)`.
    public func snapshot() -> [String: Double] { read() }

    /// Forgets one set list's note (it was deleted, or the server's copy was put back).
    public func forget(_ setlistId: String) {
        var all = read()
        all.removeValue(forKey: setlistId)
        defaults.set(all, forKey: key)
    }

    /// Forgets everything (sign-out).
    public func clearAll() { defaults.removeObject(forKey: key) }
}
