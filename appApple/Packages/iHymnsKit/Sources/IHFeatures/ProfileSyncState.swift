// ProfileSyncState.swift
// IHFeatures
//
// ELI5: The app's notebook for the shared-settings sync, kept per signed-in
// person: where it had got to on the account (the cursor), what it last agreed
// with the account for each setting (the baseline), and what is waiting to be
// sent (the outbox).
//
// DETAILED: PR 3b step I4 (#2180). The web keeps these as an outbox plus a
// cursor in `localStorage` (`js/modules/profile-sync.js`); the app keeps the
// same three things in one small JSON value per person in `UserDefaults`.
// Keying by person is rule A7 of the account rewrite: one person's waiting
// changes must never be sent as another's. Nothing here is a secret or content:
// it holds only setting ids and short values (a theme word, a number, a flag).
//
// The BASELINE is the app-specific part. The web hears about a changed setting
// through a call at each write; the Apple preferences are written by SwiftUI
// `@AppStorage` properties that offer no such hook. So instead of watching
// writes, each sync compares what the device holds now with the baseline (the
// value last agreed with the account) and queues the difference. It also makes
// the two web rules automatic: a value that came FROM the account is stored as
// the baseline at once, so it is never sent back; and a setting still waiting in
// the outbox is never overwritten by something read from the account.
import Foundation
import IHModels

/// The baseline for one setting: the value last agreed with the account, or
/// `nil` when the account holds none.
///
/// ELI5: "The account and I agreed this setting is X (or unset)."
struct ProfileBaselineEntry: Codable, Equatable, Sendable {
    let value: ProfileValue?
}

/// One change waiting to be sent.
///
/// ELI5: "Still to tell the account: set theme to dark."
struct ProfileOutboxItem: Codable, Equatable, Sendable {
    /// `"set"` or `"delete"`.
    let operation: String
    let value: ProfileValue?
    /// A counter that goes up with every queued change, so "was this item changed
    /// while the request was in flight?" is a number comparison.
    let seq: Int

    /// The stored name for `operation` stays `op`, so a queue saved by an earlier build still loads.
    private enum CodingKeys: String, CodingKey { case operation = "op", value, seq }
}

/// Everything remembered for one person.
struct ProfileSyncState: Codable, Equatable, Sendable {
    var cursor: Int = 0
    /// Whether the first full read (and the claim after it) has happened on this device for this person.
    var claimed: Bool = false
    var seq: Int = 0
    var baseline: [String: ProfileBaselineEntry] = [:]
    var outbox: [String: ProfileOutboxItem] = [:]
}

/// Who the display settings on this device belong to.
///
/// ELI5: "Nobody's yet", "Person 7's, and they are signed in", or "Person 7 used them last and has left".
enum DisplaySettingsHolder: Equatable, Sendable {
    case unknown
    /// The person is signed in and every difference between the device and their notebook is their own doing.
    case held(Int)
    /// The person has left; whatever is on the device now is not theirs to send.
    case left(Int)

    /// The one stored text (`held:7`, `left:7`); nil for "unknown".
    var stored: String? {
        switch self {
        case .unknown: nil
        case .held(let id): "held:\(id)"
        case .left(let id): "left:\(id)"
        }
    }

    init?(stored text: String) {
        let parts = text.split(separator: ":", maxSplits: 1).map(String.init)
        guard parts.count == 2, let id = Int(parts[1]) else { return nil }
        switch parts[0] {
        case "held": self = .held(id)
        case "left": self = .left(id)
        default: return nil
        }
    }
}

/// One change waiting to be sent, as the person sees and agrees to it: which setting, what to do and to what.
///
/// ELI5: "Set the theme to dark." Matching by these three, never by queue number, is safe when the queue is renumbered.
struct ProfileAgreedChange: Equatable, Sendable {
    let id: String
    let operation: String
    let value: ProfileValue?
}

extension ProfileSyncState {
    /// The ONE scan: compares each bound setting on the device with the notebook and queues the differences. A setting
    /// with no notebook entry adopts the device value as its starting point (it is never sent), so only a later change
    /// can differ from it.
    mutating func noteDeviceChanges(schema: ProfileSchema, bindings: [ProfileSettingBinding], local: ProfileLocalSettings) {
        for binding in bindings {
            guard let entry = schema.entry(id: binding.id), entry.sync == "profile_sync", entry.scope == "account" else { continue }
            let id = binding.id
            if baseline[id] == nil { baseline[id] = ProfileBaselineEntry(value: local.read(binding)) }
            let known = baseline[id]?.value
            let current = local.read(binding)
            if current == known {
                // Nothing differs now: an older queued change for this setting is stale (the person changed it back).
                outbox[id] = nil
                continue
            }
            if let current, !entry.validate(current) { continue }       // a corrupt local value is never sent
            let operation = current == nil ? "delete" : "set"
            if let queued = outbox[id], queued.operation == operation, queued.value == current { continue }
            seq += 1
            outbox[id] = ProfileOutboxItem(operation: operation, value: current, seq: seq)
        }
    }

    /// The waiting changes, oldest first, as the person agrees to them.
    var agreedChanges: [ProfileAgreedChange] {
        outbox.sorted { $0.value.seq < $1.value.seq }.map { ProfileAgreedChange(id: $0.key, operation: $0.value.operation, value: $0.value.value) }
    }
}

/// Persists `ProfileSyncState`, one value per person id.
///
/// ELI5: The shelf the notebooks sit on, one per person.
struct ProfileSyncStateStore: @unchecked Sendable {
    private let defaults: UserDefaults
    private let keyPrefix: String

    init(defaults: UserDefaults = .standard, keyPrefix: String = "ihProfileSync.") {
        self.defaults = defaults
        self.keyPrefix = keyPrefix
    }

    /// The notebook for `userId`, or a fresh one (an unreadable value is treated as missing).
    func load(userId: Int) -> ProfileSyncState {
        guard
            let data = defaults.data(forKey: keyPrefix + String(userId)),
            let state = try? JSONDecoder().decode(ProfileSyncState.self, from: data)
        else { return ProfileSyncState() }
        return state
    }

    func save(_ state: ProfileSyncState, userId: Int) {
        guard let data = try? JSONEncoder().encode(state) else { return }
        defaults.set(data, forKey: keyPrefix + String(userId))
    }

    /// Who the device's display settings belong to right now (one stored value, so no half-written state exists).
    /// An older build stored a bare number under `deviceOwner`: it is read as "left by" that person.
    func holder() -> DisplaySettingsHolder {
        if let text = defaults.string(forKey: keyPrefix + "holder"), let holder = DisplaySettingsHolder(stored: text) { return holder }
        if let older = defaults.object(forKey: keyPrefix + "deviceOwner") as? Int { return .left(older) }
        return .unknown
    }

    func setHolder(_ holder: DisplaySettingsHolder) {
        defaults.removeObject(forKey: keyPrefix + "deviceOwner")
        if let text = holder.stored { defaults.set(text, forKey: keyPrefix + "holder") } else { defaults.removeObject(forKey: keyPrefix + "holder") }
    }

    /// Forgets everything for `userId` (sign-out).
    func clear(userId: Int) {
        defaults.removeObject(forKey: keyPrefix + String(userId))
    }
}
