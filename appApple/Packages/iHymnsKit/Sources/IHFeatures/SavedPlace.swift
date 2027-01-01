// SavedPlace.swift
// IHFeatures
//
// ELI5: A snapshot of "where the reader is" (which section, which song in each section, and the screens
// opened on top) that can be written down and read back, so the app reopens on the same song after it
// was closed in the background. It is forgiving: a damaged or older snapshot never crashes the app, the
// broken part is just left out.
//
// DETAILED (#2283, plan docs/plans/duo-keep-place-taps-2283.md section 5, D-023): stored by the shell with
// `@SceneStorage` (per window; Apple's own convention is that a force-quit forgets it, which the owner
// chose, D-023 Q2). Each selection and each saved path is its own small blob, so one that cannot be read
// (a screen type that changed) only drops that one part. Personal routes (set lists) are removed at
// sign-out and when the set list no longer exists.
// https://developer.apple.com/documentation/swiftui/scenestorage
import Foundation
import SwiftUI

public struct SavedPlace: Codable, Equatable, Sendable {
    /// The snapshot format. A snapshot with another number is ignored whole.
    public static let currentVersion = 1

    public var version: Int = SavedPlace.currentVersion
    public var selectedSection: RootSection?
    /// One JSON blob per section (key: the section's raw value).
    public var selections: [String: Data] = [:]
    public var paths: [String: Data] = [:]
    /// Sections whose pushed screens could not be written down (`NavigationPath.codable` was `nil`, which
    /// happens when a value of a type that is not `Codable` was pushed). The pick is still kept; only the
    /// screens on top of it are lost, and this list says so out loud instead of dropping them silently.
    public var unsavedPathSections: [String] = []
    public var libraryShelf: String?

    public init() {}

    private enum CodingKeys: String, CodingKey { case version, selectedSection, selections, paths, unsavedPathSections, libraryShelf }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        version = try c.decodeIfPresent(Int.self, forKey: .version) ?? SavedPlace.currentVersion
        // A section this version does not know must not lose the rest of the saved place.
        let name = try c.decodeIfPresent(String.self, forKey: .selectedSection)
        selectedSection = name.flatMap(RootSection.init(savedName:))
        libraryShelf = try c.decodeIfPresent(String.self, forKey: .libraryShelf)
        if name == "setlists" { libraryShelf = LibraryShelf.setlists.rawValue }
        selections = try c.decodeIfPresent([String: Data].self, forKey: .selections) ?? [:]
        paths = try c.decodeIfPresent([String: Data].self, forKey: .paths) ?? [:]
        unsavedPathSections = try c.decodeIfPresent([String].self, forKey: .unsavedPathSections) ?? []
        // Places saved under the old Favourites and Setlists sections move to My Library.
        for old in name == "favorites" ? ["favorites", "setlists"] : ["setlists", "favorites"] {
            if let data = selections.removeValue(forKey: old), selections["library"] == nil { selections["library"] = data }
            if let data = paths.removeValue(forKey: old), paths["library"] == nil { paths["library"] = data }
        }
    }

    // MARK: - Capture and restore

    /// Writes down the state's current place (list sections only; Live and Settings keep nothing).
    @MainActor
    public static func capture(from state: AppNavigationState) -> SavedPlace {
        var place = SavedPlace()
        place.selectedSection = state.sheetSection ?? state.selectedSection
        place.libraryShelf = state.libraryShelf == .favorites ? nil : state.libraryShelf.rawValue
        for section in RootSection.allCases where section.hasListAndSongSplit {
            if let route = state.selection[section], let data = try? JSONEncoder().encode(route) {
                place.selections[section.rawValue] = data
            }
            if let path = state.paths[section], !path.isEmpty {
                if let representation = path.codable, let data = try? JSONEncoder().encode(representation) {
                    place.paths[section.rawValue] = data
                } else {
                    place.unsavedPathSections.append(section.rawValue)
                }
            }
        }
        return place
    }

    /// Puts the place back into `state`, but only where nothing has been chosen yet this launch, so a link
    /// that opened the app always wins over the remembered place. Anything that cannot be read is skipped.
    @MainActor
    public func restore(into state: AppNavigationState) {
        guard state.selection.isEmpty, state.paths.isEmpty else { return }
        for section in RootSection.allCases where section.hasListAndSongSplit {
            if let data = selections[section.rawValue], let route = try? JSONDecoder().decode(SectionRoute.self, from: data) {
                state.selection[section] = route
                state.compactColumn[section] = .detail
            }
            if let data = paths[section.rawValue],
               let representation = try? JSONDecoder().decode(NavigationPath.CodableRepresentation.self, from: data) {
                state.paths[section] = NavigationPath(representation)
            }
        }
        // A launch route (a demo screen, a link) may already have picked a section; only fill in Home.
        if let shelf = libraryShelf.flatMap(LibraryShelf.init(rawValue:)) { state.libraryShelf = shelf }
        if state.selectedSection == .home, let selectedSection { state.go(to: selectedSection) }
    }

    // MARK: - Storage form

    /// The bytes to store, or `nil` when there is nothing worth keeping.
    public func encoded() -> Data? {
        guard !selections.isEmpty || !paths.isEmpty || (selectedSection ?? .home) != .home else { return nil }
        return try? JSONEncoder().encode(self)
    }

    /// Reads stored bytes. A damaged blob, or one from another snapshot version, gives `nil` (start fresh).
    public static func decoded(_ data: Data?) -> SavedPlace? {
        guard let data, let place = try? JSONDecoder().decode(SavedPlace.self, from: data),
              place.version == currentVersion else { return nil }
        return place
    }

    // MARK: - Cleaning

    /// Removes set list routes (and the Setlists section's pushed screens) whose set list no longer exists.
    @MainActor
    public static func pruneSetlists(in state: AppNavigationState, existingIds: Set<String>) {
        for section in RootSection.allCases {
            switch state.selection[section] {
            case .setlist(let id)? where !existingIds.contains(id):
                state.clearSelection(section)
            case .pager(let request)? where request.setlistId.map({ !existingIds.contains($0) }) ?? false:
                state.clearSelection(section)
            default: break
            }
        }
    }

    /// Removes everything personal at sign-out: every set list route, and the Setlists section's screens.
    @MainActor
    public static func clearPersonal(in state: AppNavigationState) {
        #if DEBUG
        if ProcessInfo.processInfo.arguments.contains("-IHYMNS_DEMO_SERVICE") { return }   // UI tests: a demo service is not personal data
        #endif
        for section in RootSection.allCases {
            if state.selection[section]?.isPersonal == true { state.clearSelection(section) }
            if case .pager(let request)? = state.selection[section], request.setlistId != nil { state.clearSelection(section) }
        }
        if state.libraryShelf == .setlists { state.popToRoot(.library) }
    }
}
