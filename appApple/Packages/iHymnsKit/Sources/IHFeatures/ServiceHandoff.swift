// ServiceHandoff.swift
// IHFeatures
//
// ELI5: Start a service on your iPhone, pick up your iPad or Mac, and the same set list opens there
// on the same song. Only the set list's id and the slot number travel between the devices. No title
// and no words ever do.
//
// DETAILED (#2305 phase A6, decisions D-037, D-038, D-017..D-020; rules #51, #54, #56, #57): an
// `NSUserActivity` of our own type carries exactly two things, the set list id and the SLOT (place in
// the running order, never a song id, so a song sung twice keeps its place, rule #51). The receiving
// device reads its OWN live copy of the set list and takes the song at that slot, so a reorder made
// on the other device is honoured, and a title is only ever shown through the pager's own
// public-domain filter. If the set list is not on this device (not synced yet, deleted, signed in as
// someone else), or the slot is no longer in it, nothing is guessed: the person lands on their set
// lists (or on that set list's own page) and nothing is started. Pure logic is kept apart from the
// SwiftUI glue so `swift test` runs the real decisions.
// https://developer.apple.com/documentation/foundation/nsuseractivity
// https://developer.apple.com/documentation/swiftui/view/onContinueUserActivity(_:perform:)
import Foundation
import IHModels
import SwiftUI

public enum ServiceHandoff {
    /// Our own activity type. It must also be listed under `NSUserActivityTypes` in the app's Info.plist
    /// for another device to be offered it (see the handoff document: owner decision pending).
    public static let activityType = "app.ihymns.service"
    public static let setlistIdKey = "setlistId"
    public static let slotKey = "slot"
    /// A set list id is client-made, like "slist-4f9a2c1b"; anything else is refused.
    static let maxIdLength = 64
    static let maxSlot = 9_999

    /// What the other device asked for: just the set list and the slot.
    public struct Target: Sendable, Equatable {
        public let setlistId: String
        public let slot: Int
    }

    /// What this device does with it.
    public enum Resolution: Sendable, Equatable {
        /// Open the pager on this set list at this slot (the song comes from OUR live copy).
        case openService(songId: SongID, slot: Int)
        /// The set list is here but the slot is not: open the set list itself, start nothing.
        case openSetlist(String)
        /// No such set list on this device: open the set lists list, start nothing.
        case missing
    }

    /// The only data an activity may carry.
    public static func userInfo(setlistId: String, slot: Int) -> [String: Any] {
        [setlistIdKey: setlistId, slotKey: slot]
    }

    /// Reads an incoming activity's data. Anything unexpected (wrong type, odd characters, too long,
    /// negative or huge slot) gives `nil`, which the caller treats as "nothing to continue".
    public static func target(from userInfo: [AnyHashable: Any]?) -> Target? {
        guard let userInfo,
              let id = userInfo[setlistIdKey] as? String,
              let slot = userInfo[slotKey] as? Int,
              isPlausibleId(id), (0...maxSlot).contains(slot) else { return nil }
        return Target(setlistId: id, slot: slot)
    }

    static func isPlausibleId(_ id: String) -> Bool {
        guard !id.isEmpty, id.utf8.count <= maxIdLength else { return false }
        return id.unicodeScalars.allSatisfy { ($0.value < 128) && (CharacterSet.alphanumerics.contains($0) || $0 == "-" || $0 == "_") }
    }

    /// Decides from THIS device's live set lists. By slot, never by song id (rule #51).
    public static func resolve(_ target: Target, in setlists: [Setlist]) -> Resolution {
        guard let setlist = setlists.first(where: { $0.id == target.setlistId }) else { return .missing }
        guard setlist.songs.indices.contains(target.slot) else { return .openSetlist(setlist.id) }
        return .openService(songId: setlist.songs[target.slot].songId, slot: target.slot)
    }
}

/// Set while a service pager is on screen: the song page below it must not advertise its own
/// activity, or the system could offer the plain song instead of the service.
private struct ServiceHandoffOwnsActivityKey: EnvironmentKey { static let defaultValue = false }

extension EnvironmentValues {
    var serviceHandoffOwnsActivity: Bool {
        get { self[ServiceHandoffOwnsActivityKey.self] }
        set { self[ServiceHandoffOwnsActivityKey.self] = newValue }
    }
}

extension View {
    /// Advertises the running service for Handoff while it is on screen (iOS, macOS, visionOS only).
    @ViewBuilder
    func serviceHandoff(setlistId: String?, slot: Int) -> some View {
        #if os(iOS) || os(macOS) || os(visionOS)
        if let setlistId {
            self
                .environment(\.serviceHandoffOwnsActivity, true)
                .userActivity(ServiceHandoff.activityType) { activity in
                    activity.isEligibleForHandoff = true
                    activity.addUserInfoEntries(from: ServiceHandoff.userInfo(setlistId: setlistId, slot: slot))
                }
        } else {
            self
        }
        #else
        self
        #endif
    }

    /// Receives a service handed off from another device.
    @ViewBuilder
    func onContinueService(_ perform: @escaping (ServiceHandoff.Target) -> Void) -> some View {
        #if os(iOS) || os(macOS) || os(visionOS)
        onContinueUserActivity(ServiceHandoff.activityType) { activity in
            if let target = ServiceHandoff.target(from: activity.userInfo) { perform(target) }
        }
        #else
        self
        #endif
    }
}
