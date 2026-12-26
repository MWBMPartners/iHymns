// SyncStatusRules.swift
// IHFeatures
//
// ELI5: The plain words for "has what I changed reached my account?": up to date, waiting to send, offline, paused, or a
// problem. This file only decides WHICH words; it never touches the network, the clock or the screen.
//
// DETAILED: #2300 phase A6, the Apple twin of the web's `js/modules/sync-status.js` (W5, decision D-036). The order of
// the line is the web's: offline, then "could not sync", then "N changes waiting", then "Synced ...", then "Not synced
// yet". The "saving is paused" banner is a separate thing (the site-wide brake `app_status.accountWrites == false`, or a
// refused write: HTTP 409 plus the reason word `account_writes_off_here`) and can show beside any state. An unknown is
// never shown as a pause: a missing flag means no banner. Failures are read from status PLUS reason word (rule #35),
// never from the server's sentence. The waiting count is the one `prepareSignOut()` uses (rule #54): there is no second
// queue and no second list of what counts.
import Foundation
import IHAPI

/// What the status line shows.
///
/// ELI5: The six moods of the line.
public enum SyncLineState: String, Sendable, Equatable {
    /// Nobody is signed in, so nothing is shown.
    case hidden
    case offline
    /// Signed in, but the account number is not known yet, so nothing can be edited or sent (plan section 2.3).
    case connecting
    case problem
    case waiting
    case synced
    /// Signed in, but nothing has been sent or received yet this run.
    case idle
}

/// Why the last attempt did not work, from status plus reason word.
///
/// ELI5: "Offline", "paused by the site", "signed out" or "something else".
public enum SyncFailureKind: Sendable, Equatable {
    case offline
    case paused
    case signedOut
    case other

    /// Reads a thrown error. Anything that is not an `APIError` is `.other`.
    public init(_ error: Error) {
        let refusal = AccountRefusal(error)
        if refusal.status == nil, let api = error as? APIError, case .offline = api { self = .offline; return }
        if refusal.isSavingPaused { self = .paused; return }
        if refusal.status == 401 { self = .signedOut; return }
        self = .other
    }
}

/// What to draw.
public struct SyncLine: Sendable, Equatable {
    public let state: SyncLineState
    public let text: String
    public let showsRetry: Bool
    /// The paused sentence, or nil when saving is not paused.
    public let bannerText: String?
    public let waiting: Int
}

public enum SyncStatusRules {
    /// The paused sentence (the web's, word for word, D-036).
    public static let pausedBanner = "Saving is paused. Your changes are kept on this device."
    /// How the paused banner says it ends, and the button that checks now.
    public static let pausedResumeHint = "It starts again by itself when saving is switched back on."
    public static let checkAgainLabel = "Check Again"
    public static let retryLabel = "Retry"
    /// Shown while the sign-in is known but the account number is not yet.
    public static let connectingText = "Connecting to your account"
    /// The label on a set list the account refused for its own reason (for example too large). It stays on the device, marked.
    public static let notSavedLabel = "Not saved"
    public static let notSavedReason = "This set list is too large for your account, so it is kept only on this device. Remove some songs to save it."

    /// "just now", "2 min ago", "3 hours ago", "2 days ago". A negative or missing time reads "just now".
    public static func formatAgo(_ seconds: TimeInterval) -> String {
        let minutes = seconds.isFinite && seconds > 0 ? Int(seconds / 60) : 0
        if minutes < 1 { return "just now" }
        if minutes < 60 { return "\(minutes) min ago" }
        let hours = minutes / 60
        if hours < 24 { return hours == 1 ? "1 hour ago" : "\(hours) hours ago" }
        let days = hours / 24
        return days == 1 ? "1 day ago" : "\(days) days ago"
    }

    /// Works out the line. Only an explicit `writesPaused == true` shows the banner.
    public static func derive(
        signedIn: Bool,
        connecting: Bool = false,
        failure: SyncFailureKind?,
        writesPaused: Bool,
        waiting: Int,
        lastSuccessAt: Date?,
        now: Date
    ) -> SyncLine {
        let count = max(0, waiting)
        guard signedIn else { return SyncLine(state: .hidden, text: "", showsRetry: false, bannerText: nil, waiting: 0) }
        let banner = writesPaused ? pausedBanner : nil
        // The account number is not known yet: nothing can be edited or sent, so no count and no "synced" is shown.
        if connecting {
            return SyncLine(state: .connecting, text: connectingText, showsRetry: true, bannerText: banner, waiting: 0)
        }
        switch failure {
        case .offline?:
            return SyncLine(state: .offline, text: "Offline", showsRetry: true, bannerText: banner, waiting: count)
        case .signedOut?:
            return SyncLine(state: .problem, text: "Couldn't sync. Please sign in again.", showsRetry: false, bannerText: banner, waiting: count)
        case .other?:
            return SyncLine(state: .problem, text: "Couldn't sync", showsRetry: true, bannerText: banner, waiting: count)
        case .paused?, nil:
            break
        }
        if count > 0 {
            let words = count == 1 ? "1 change waiting" : "\(count) changes waiting"
            return SyncLine(state: .waiting, text: words, showsRetry: !writesPaused, bannerText: banner, waiting: count)
        }
        if let last = lastSuccessAt {
            return SyncLine(state: .synced, text: "Synced \(formatAgo(now.timeIntervalSince(last)))", showsRetry: false, bannerText: banner, waiting: 0)
        }
        return SyncLine(state: .idle, text: "Not synced yet", showsRetry: false, bannerText: banner, waiting: 0)
    }

    /// The sentence for a screen reader, said only when the STATE changed (never for passing minutes or a changed number alone).
    public static func announcement(from old: SyncLine?, to new: SyncLine) -> String? {
        guard let old, old.state != new.state else { return nil }
        if new.state == .hidden || new.state == .idle { return nil }
        return new.text
    }
}
