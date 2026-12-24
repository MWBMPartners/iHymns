// ServiceRun.swift
// IHModels
//
// ELI5: When the leader runs a set list as a service, the server tells every follower where we are
// ("song 3 of 7"), what the step is ("Prayer" is a cue card, not a song) and what comes next. These are
// the small safe shapes for that, plus the exact words a follower's screen shows for them. The Apple TV's
// Live tab and (later) the iPhone follower use the same words, so they cannot disagree with the web.
//
// DETAILED (#2341, plan F1, D-037/D-038, rule #57): mirrors the web's `followerRunView()` in
// `js/modules/service-run.js` word for word, and the server's `serviceMode_followerRunShape()`
// (`includes/service_mode.php`). Rules this file keeps:
//   - A follower is NEVER given the next song's id, so nothing here has one.
//   - A next song carries a title ONLY when the server said `available: true`; otherwise the line reads
//     "Next: song 4 of 7" with no title (D-038 item 2). The title is never guessed from anywhere else.
//   - Anything odd (a bad position, an unknown `kind`) makes the whole block "no strip", never a failed
//     poll: `LiveBroadcastState` decodes `run` with `try?`, so an older or newer server cannot break a poll.
import Foundation

/// One step the leader is on, or the one after it.
public enum ServiceRunItem: Sendable, Equatable, Codable {
    /// A song. `title` is present only for the NEXT song, only when the server said this follower may see it.
    case song(title: String?)
    /// A cue card such as "Prayer" or "Sermon".
    case cue(label: String)

    private enum CodingKeys: String, CodingKey { case kind, available, title, label }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        switch try c.decode(String.self, forKey: .kind) {
        case "cue":
            self = .cue(label: ((try? c.decodeIfPresent(String.self, forKey: .label)) ?? nil) ?? "")
        case "song":
            let available = ((try? c.decodeIfPresent(Bool.self, forKey: .available)) ?? nil) == true
            let title = ((try? c.decodeIfPresent(String.self, forKey: .title)) ?? nil) ?? ""
            self = .song(title: available && !title.isEmpty ? title : nil)
        default:
            throw DecodingError.dataCorruptedError(forKey: .kind, in: c, debugDescription: "unknown run item kind")
        }
    }

    public func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        switch self {
        case .cue(let label):
            try c.encode("cue", forKey: .kind)
            try c.encode(label, forKey: .label)
        case .song(let title):
            try c.encode("song", forKey: .kind)
            try c.encode(title != nil, forKey: .available)
            try c.encodeIfPresent(title, forKey: .title)
        }
    }
}

/// Where the leader is in a running service: "step `position` of `total`".
public struct ServiceRun: Sendable, Equatable, Codable {
    public let position: Int
    public let total: Int
    /// The leader's "Show the order" switch. Off means the follower gets no strip (plan F1).
    public let showOrder: Bool
    public let current: ServiceRunItem?
    public let next: ServiceRunItem?

    public init(position: Int, total: Int, showOrder: Bool = true, current: ServiceRunItem? = nil, next: ServiceRunItem? = nil) {
        self.position = position
        self.total = total
        self.showOrder = showOrder
        self.current = current
        self.next = next
    }

    private enum CodingKeys: String, CodingKey { case position, total, showOrder, current, next }

    /// Throws for a block the web would also refuse (position below 1, total below position).
    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        let position = try c.decode(Int.self, forKey: .position)
        let total = try c.decode(Int.self, forKey: .total)
        guard position >= 1, total >= position else {
            throw DecodingError.dataCorruptedError(forKey: .position, in: c, debugDescription: "bad run position")
        }
        self.position = position
        self.total = total
        self.showOrder = ((try? c.decodeIfPresent(Bool.self, forKey: .showOrder)) ?? nil) ?? true
        self.current = (try? c.decodeIfPresent(ServiceRunItem.self, forKey: .current)) ?? nil
        self.next = (try? c.decodeIfPresent(ServiceRunItem.self, forKey: .next)) ?? nil
    }
}

/// The words a follower's screen shows for a `ServiceRun` (the Swift twin of the web's `followerRunView`).
public struct ServiceRunPresentation: Sendable, Equatable {
    /// "Song" or "Step" ("Step" once any step in this service has been a cue card).
    public let noun: String
    public let position: Int
    public let total: Int
    /// True when the leader is on a cue card.
    public let isCue: Bool
    /// The cue card's big text ("Prayer"); empty when the leader is on a song.
    public let cueTitle: String
    /// "Song 3 of 7".
    public let countText: String
    /// "Next: Abide with Me", "Next: song 4 of 7" (title hidden) or "Last song".
    public let nextText: String
    public let showOrder: Bool
    public let isLast: Bool

    public init?(run: ServiceRun, sawCue: Bool) {
        guard run.position >= 1, run.total >= run.position else { return nil }
        var currentIsCue = false
        var currentLabel = ""
        if case .cue(let label)? = run.current { currentIsCue = true; currentLabel = label }
        var nextIsCue = false
        if case .cue? = run.next { nextIsCue = true }
        let noun = (currentIsCue || nextIsCue || sawCue) ? "Step" : "Song"
        let last = run.position >= run.total

        let nextText: String
        if last {
            nextText = "Last \(noun.lowercased())"
        } else if case .cue(let label)? = run.next {
            let trimmed = label.trimmingCharacters(in: .whitespacesAndNewlines)
            nextText = "Next: \(trimmed.isEmpty ? "next step" : trimmed)"
        } else if case .song(let title?)? = run.next {
            nextText = "Next: \(title)"
        } else {
            nextText = "Next: \(noun.lowercased()) \(run.position + 1) of \(run.total)"
        }

        self.noun = noun
        self.position = run.position
        self.total = run.total
        self.isCue = currentIsCue
        let trimmedLabel = currentLabel.trimmingCharacters(in: .whitespacesAndNewlines)
        self.cueTitle = currentIsCue ? (trimmedLabel.isEmpty ? "Next step" : trimmedLabel) : ""
        self.countText = "\(noun) \(run.position) of \(run.total)"
        self.nextText = nextText
        self.showOrder = run.showOrder
        self.isLast = last
    }

    /// "Song 3 of 7 · Next: Abide with Me" — the strip's one line.
    public var stripText: String { "\(countText) · \(nextText)" }

    /// What VoiceOver says when the step changes (same words as the web's announcer).
    public var announcement: String {
        isCue ? "\(countText): \(cueTitle). \(nextText)." : "\(countText). \(nextText)."
    }
}

/// The quiet "Order changed" notice (D-038 item 1). It is shown when the leader's place has NOT moved but
/// what comes after it has, which means the plan was edited on another device during the service.
public enum ServiceRunOrderChange {
    /// The notice text, or nil when nothing the follower would notice changed (or the order is hidden).
    public static func notice(previous: ServiceRun?, current: ServiceRun, sawCue: Bool) -> String? {
        guard let previous, previous.showOrder, current.showOrder, previous.position == current.position else { return nil }
        guard let view = ServiceRunPresentation(run: current, sawCue: sawCue) else { return nil }
        let oldLast = previous.position >= previous.total
        if oldLast && view.isLast { return nil }
        if !oldLast && view.isLast { return "Order changed: this is now the last \(view.noun.lowercased())" }
        switch current.next {
        case .cue(let label)?:
            let trimmed = label.trimmingCharacters(in: .whitespacesAndNewlines)
            return previous.next == current.next ? nil : "Order changed: Next is now \(trimmed.isEmpty ? "a step" : trimmed)"
        case .song(let title?)?:
            return previous.next == current.next ? nil : "Order changed: Next is now \(title)"
        default:
            // The next title is hidden from this follower, so say only that the order changed.
            return (oldLast || previous.total != current.total || previous.next != current.next) ? "Order changed" : nil
        }
    }
}
