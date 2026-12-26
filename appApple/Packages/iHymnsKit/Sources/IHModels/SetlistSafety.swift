// SetlistSafety.swift
// IHModels
//
// ELI5: Two small helpers for set lists. One sends a set list to the server together with "I changed this N
// seconds ago". The other makes a copy of a set list: same songs, a new id, a "Copy of ..." name, and nothing
// else (no share link, no helpers who can edit it, no schedule).
//
// DETAILED: #2300 phase A5.
//  - `AgedSetlist` encodes exactly what `Setlist` encodes, plus `ageSeconds` when there is one. The server
//    subtracts the age from its own clock to decide which change is newest on a clash (web W6, `setlist_versions.php`).
//    A negative age is clamped to 0 here, as the server also does.
//  - `Setlist.duplicate(existingNames:)` is the client-side duplicate (web #2291 has no server action either).
//    It copies ONLY the name and the songs (each song keeps its own extras, such as the leader's private notes,
//    because those are the person's own). The copy has a NEW id and no `createdAt`/`updatedAt`, and NONE of the
//    top-level extras: the extras are where the server puts a share link, the collaborators, the schedule, an
//    expiry date and the service plan, and a copy must never inherit any of them. The name rule is
//    "Copy of NAME", then "Copy of NAME 2", "Copy of NAME 3" and so on until it is unused, cut to the server's
//    200 character limit.
import Foundation

/// A set list plus how long ago it was last changed on this device, ready to send.
public struct AgedSetlist: Sendable, Encodable {
    public let setlist: Setlist
    public let ageSeconds: Int?

    public init(setlist: Setlist, ageSeconds: Int?) {
        self.setlist = setlist
        self.ageSeconds = ageSeconds.map { max(0, $0) }
    }

    private enum AgeKey: String, CodingKey { case ageSeconds }

    public func encode(to encoder: Encoder) throws {
        try setlist.encode(to: encoder)
        if let ageSeconds {
            var container = encoder.container(keyedBy: AgeKey.self)
            try container.encode(ageSeconds, forKey: .ageSeconds)
        }
    }
}

extension Setlist {
    /// The server's limit on a set list name.
    public static let maximumNameLength = 200

    /// The name for a copy of `name`: "Copy of NAME", or the first "Copy of NAME 2", "... 3" that no name in
    /// `existingNames` already uses (compared ignoring capitals), cut to `maximumNameLength`.
    public static func copyName(of name: String, existingNames: [String]) -> String {
        let taken = Set(existingNames.map { $0.lowercased() })
        let base = name.trimmingCharacters(in: .whitespacesAndNewlines)
        let stem = base.isEmpty ? "Untitled" : base
        var attempt = 1
        while true {
            let suffix = attempt == 1 ? "" : " \(attempt)"
            let prefix = "Copy of "
            let room = max(1, maximumNameLength - prefix.count - suffix.count)
            let candidate = prefix + String(stem.prefix(room)) + suffix
            if !taken.contains(candidate.lowercased()) { return candidate }
            attempt += 1
        }
    }

    /// A copy of this set list: a new id, a copied name, the same songs, and nothing else. See the file header.
    public func duplicate(existingNames: [String]) -> Setlist {
        Setlist(
            id: Setlist.makeId(),
            name: Setlist.copyName(of: name, existingNames: existingNames),
            songs: songs,
            createdAt: nil,
            updatedAt: nil,
            extras: [:]
        )
    }
}
