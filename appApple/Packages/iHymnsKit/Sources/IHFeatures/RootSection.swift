// RootSection.swift
// IHFeatures
//
// ELI5: The list of places the app has (Home, Search, Number and so on), which of them sit along the
// bottom of an iPhone, and how a screen asks to go to one.
//
// DETAILED: #2580, D-074 and D-246 (the default iPhone bar), D-247 (the name "My Library", kept in
// `title` here and nowhere else). Every change of section goes through `AppNavigationState.go(to:)`: a
// section that is not in the iPhone's bar opens as a sheet, so a Siri shortcut or the live banner can
// never select a tab that is not there.

/// The top-level screens `RootContainerView` switches between — a tab on
/// iPhone, a sidebar row on iPad/Mac/vision. `public` (moved out of
/// `RootContainerView.swift`, where it was `private`) so `IHymnsApp.swift`'s
/// Mac `CommandGroup` can target one by name (e.g. `navigationState
/// .selectedSection = .search` for ⌘F).
public enum RootSection: String, CaseIterable, Identifiable, Hashable, Sendable, Codable {
    case home
    case search
    case number
    case songbooks
    case library
    case live
    case settings
    case shuffle

    /// Reads a saved name; the old Favourites and Setlists sections are now My Library.
    public init?(savedName: String) {
        switch savedName {
        case "favorites", "setlists": self = .library
        default: self.init(rawValue: savedName)
        }
    }

    public init(from decoder: Decoder) throws {
        let name = try decoder.singleValueContainer().decode(String.self)
        guard let section = RootSection(savedName: name) else {
            throw DecodingError.dataCorrupted(.init(codingPath: decoder.codingPath, debugDescription: "Unknown section \(name)"))
        }
        self = section
    }

    /// The sections listed in the Mac and Vision sidebar and the Mac "Go" menu.
    public static let sidebar = allCases.filter { $0 != .shuffle }

    public var id: String { rawValue }

    public var title: String {
        switch self {
        case .home: "Home"
        case .search: "Search"
        case .number: "Number"
        case .songbooks: "Songbooks"
        case .library: "My Library"
        case .live: "Live & TV"
        case .settings: "Settings"
        case .shuffle: "Shuffle"
        }
    }

    public var systemImage: String {
        switch self {
        case .home: "house"
        case .search: "magnifyingglass"
        case .number: "number"
        case .songbooks: "books.vertical"
        case .library: "heart.text.square"
        case .live: "dot.radiowaves.left.and.right"
        case .settings: "gearshape"
        case .shuffle: "shuffle"
        }
    }

    /// Command plus this digit opens the section on the Mac; Shuffle has its own "Random Song".
    public var keyboardShortcutDigit: Character {
        switch self {
        case .home: "1"
        case .search: "2"
        case .number: "3"
        case .songbooks: "4"
        case .library: "5"
        case .live: "6"
        case .settings: "7"
        case .shuffle: "8"
        }
    }
}

/// The shelves inside My Library.
public enum LibraryShelf: String, CaseIterable, Identifiable, Sendable {
    case favorites, setlists, saved, history

    public var id: String { rawValue }

    public var title: String {
        switch self {
        case .favorites: "Favourites"
        case .setlists: "Set Lists"
        case .saved: "Saved"
        case .history: "History"
        }
    }
}

/// Which sections show: the chosen ones in an iPhone's bottom bar, everything where there is room.
public struct TabPlan: Equatable, Sendable {
    /// D-246.
    public static let standard: [RootSection] = [.home, .search, .number, .songbooks, .library]
    public static let maximum = 7
    /// Where the person's own choice is kept on this device; empty means the default.
    public static let storageKey = "ihTabChoice"

    public let chosen: [RootSection]

    public init(chosen: [RootSection] = TabPlan.standard) {
        var unique: [RootSection] = []
        for section in chosen where !unique.contains(section) { unique.append(section) }
        // Home cannot be removed.
        unique = Array(unique.prefix(TabPlan.maximum))
        if !unique.contains(.home) { unique = [.home] + unique.prefix(TabPlan.maximum - 1) }
        self.chosen = unique
    }

    /// Reads the kept choice. Nothing kept, or nothing this version knows, is the default.
    public init(saved: String) {
        let names = saved.split(separator: ",").compactMap { RootSection(savedName: String($0)) }
        self.init(chosen: names.isEmpty ? TabPlan.standard : names)
    }

    /// What to keep. The default is kept as nothing, so it follows a later change of default.
    public var saved: String { chosen == TabPlan.standard ? "" : chosen.map(\.rawValue).joined(separator: ",") }

    /// The sections that could still be added.
    public var available: [RootSection] { RootSection.allCases.filter { !chosen.contains($0) } }

    public var canAdd: Bool { chosen.count < TabPlan.maximum }

    public func adding(_ section: RootSection) -> TabPlan {
        canAdd ? TabPlan(chosen: chosen + [section]) : self
    }

    public func removing(_ section: RootSection) -> TabPlan {
        TabPlan(chosen: chosen.filter { $0 != section })
    }

    /// Sections an iPhone can only reach from Home's menu: not in the bar and with no button of their own.
    public static func withoutATab(bar: [RootSection]) -> [RootSection] {
        [RootSection.search, .number, .songbooks, .library].filter { !bar.contains($0) }
    }

    /// Every section, the chosen ones first, so each keeps its screen when the width changes.
    public var order: [RootSection] { chosen + RootSection.allCases.filter { !chosen.contains($0) } }

    public func isShown(_ section: RootSection, wide: Bool) -> Bool {
        chosen.contains(section) || (wide && section != .shuffle)
    }
}
