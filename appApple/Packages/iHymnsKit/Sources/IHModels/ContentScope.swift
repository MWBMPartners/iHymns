// ContentScope.swift
//
// ELI5: The server tells the app which of two kinds of reader it is talking to when the
// public-domain rule is on (#2280, D-017): "public-domain" (sees only confirmed public-domain
// songs, so signed-out people and the store apps) or "licensed" (sees everything). If the answer
// CHANGES — someone signs in, signs out, or a licence is gained or lost — everything this device
// saved was fetched for the OTHER kind of reader and must go, so a licensed person's copies never
// stay on a phone that now belongs to an unlicensed one.
//
// This file is the pure part: the two words, the decision, and where the last answer is
// remembered. The emptying itself lives in `IHFeatures/AppRootViewModel+ContentScope.swift`.
// It mirrors `appWeb/public_html/js/modules/content-scope.js` word for word; the Node test
// `tests/test-apple-content-scope.js` keeps the two in step.
//
// Plan: docs/plans/public-domain-store-gating-2280.md section 5, part 5.
import Foundation

/// The only two words the server sends in `contentScope`. Anything else decodes to `nil`
/// (never trusted as a value, never an error).
public enum ContentScope: String, Sendable, Equatable {
    case publicDomain = "public-domain"
    case licensed = "licensed"
}

/// What to do when the server's answer arrives.
public enum ContentScopeChange: Sendable, Equatable {
    /// The kind of reader changed: empty everything saved for the other kind.
    case clear
    /// First time seen: just note it, nothing was saved under a different kind.
    case remember
    /// Same answer, or the rule is off (no answer): leave everything alone.
    case none

    /// Pure decision. `next == nil` means the rule is off (the server sent no word), so nothing
    /// is cleared and nothing is remembered.
    public static func decide(previous: ContentScope?, next: ContentScope?) -> ContentScopeChange {
        guard let next else { return .none }
        guard let previous else { return .remember }
        return previous == next ? .none : .clear
    }
}

/// Where the last answer is remembered between launches. Not personal data (it is one of two
/// words), so it is NOT cleared at sign-out like a person's saved items; sign-out decides
/// separately whether to empty the saved songs.
public struct ContentScopeMemory: @unchecked Sendable {
    static let key = "ihymns_content_scope"
    private let defaults: UserDefaults

    public init(defaults: UserDefaults = .standard) { self.defaults = defaults }

    public func load() -> ContentScope? {
        defaults.string(forKey: Self.key).flatMap(ContentScope.init(rawValue:))
    }

    public func save(_ scope: ContentScope) { defaults.set(scope.rawValue, forKey: Self.key) }

    public func forget() { defaults.removeObject(forKey: Self.key) }
}
