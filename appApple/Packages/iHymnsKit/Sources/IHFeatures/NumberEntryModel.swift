// NumberEntryModel.swift
// IHFeatures
//
// ELI5: The brain of the on-screen number pad. It keeps the digits typed so far and the chosen
// songbook, and says which songs match ("Hymn 237"). The TV shows it now; the phone remote will
// show it later.
//
// DETAILED: #2340 (D-043 choice 6, plan N1). Built on `CatalogueNumberQuery`, so the number rule
// is the same as the search box's. SAFETY (rule #57): the model has NO way to fetch songs. It is
// handed the catalogue the app already holds, which the server filtered for this reader (a TV that
// may not show a song never receives it), and it only ever searches inside that list. A number that
// does not exist and a number that is hidden give the same answer, "No song with that number here",
// so the pad can never reveal that a hidden song exists. Leading zeros are ignored ("007" is 7). A
// number used in several books, or songs with no number, are all shown when no book is chosen.
import Foundation
import IHModels

/// What the pad has to say about the digits typed so far.
public enum NumberEntryResult: Equatable, Sendable {
    /// Nothing typed yet.
    case empty
    /// One or more songs match. More than one means the person must pick.
    case matches([SongSummary])
    /// Nothing matches (unknown number or a hidden song: the same words for both).
    case none

    /// Shown when nothing matches.
    public static let noneMessage = "No song with that number here"
}

/// The digits and songbook of the number pad.
public struct NumberEntryModel: Equatable, Sendable {
    /// Most digits accepted (no songbook has more than five-digit numbers).
    public static let maxDigits = 5

    /// The digits typed, as typed (leading zeros kept for display).
    public private(set) var digits = ""
    /// The chosen songbook abbreviation, or `nil` for "any book".
    public var bookAbbreviation: String?

    public init(bookAbbreviation: String? = nil) {
        self.bookAbbreviation = bookAbbreviation
    }

    public mutating func append(digit: Int) {
        guard (0...9).contains(digit), digits.count < Self.maxDigits else { return }
        digits.append(String(digit))
    }

    public mutating func deleteLast() {
        guard !digits.isEmpty else { return }
        digits.removeLast()
    }

    public mutating func clear() { digits = "" }

    /// The typed digits as a number; `nil` when nothing is typed.
    public var number: Int? { digits.isEmpty ? nil : Int(digits) }

    /// The songs in `catalogue` that match the typed number (and book, if one is chosen).
    /// `catalogue` must be the already-filtered list the app holds, never a fresh unfiltered fetch.
    public func result(in catalogue: [SongSummary]) -> NumberEntryResult {
        guard let number else { return .empty }
        let query = CatalogueNumberQuery(songbookAbbreviation: bookAbbreviation, number: number)
        let found = catalogue.filter(query.matches)
        return found.isEmpty ? .none : .matches(found)
    }

    /// The one song Go would open: set only when exactly one song matches.
    public func goTarget(in catalogue: [SongSummary]) -> SongSummary? {
        if case .matches(let songs) = result(in: catalogue), songs.count == 1 { return songs[0] }
        return nil
    }

    /// The books present in `catalogue`, by name, for the book choice. Books with no songs shown
    /// to this reader are simply absent.
    public static func books(in catalogue: [SongSummary]) -> [(abbreviation: String, name: String)] {
        var seen: [String: String] = [:]
        for song in catalogue where song.number != nil {
            seen[song.songbookAbbreviation] = song.songbookName.isEmpty ? song.songbookAbbreviation : song.songbookName
        }
        return seen.map { (abbreviation: $0.key, name: $0.value) }
            .sorted { $0.name.localizedStandardCompare($1.name) == .orderedAscending }
    }
}

/// Remembers, on this device, the last songbook chosen on a pad.
public struct NumberEntryMemory: @unchecked Sendable {
    /// The TV's pad (the default, unchanged since #2340).
    public static let tvKey = "app.ihymns.tv.numberPadBook"
    /// The Number screen on iPhone, iPad, Mac and Vision, remembered separately.
    public static let screenKey = "app.ihymns.numberScreenBook"
    private let defaults: UserDefaults
    private let key: String

    public init(defaults: UserDefaults = .standard, key: String = NumberEntryMemory.tvKey) {
        self.defaults = defaults
        self.key = key
    }

    public var lastBook: String? {
        get { defaults.string(forKey: key) }
        nonmutating set {
            if let newValue { defaults.set(newValue, forKey: key) } else { defaults.removeObject(forKey: key) }
        }
    }

    /// The remembered book, but only if it still exists in `catalogue` (a book this reader can no
    /// longer see must not stay selected and silently find nothing).
    public func lastBook(in catalogue: [SongSummary]) -> String? {
        guard let lastBook, catalogue.contains(where: { $0.songbookAbbreviation == lastBook }) else { return nil }
        return lastBook
    }
}
