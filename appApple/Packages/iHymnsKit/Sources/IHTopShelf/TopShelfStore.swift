// TopShelfStore.swift
// IHTopShelf
//
// ELI5: Where the note and its pictures live: a folder both the TV app and its banner can open
// (the "App Group"). The app writes and clears; the banner only reads.
//
// DETAILED: H2 (#2344). `read()` returns nil for a missing or damaged file, never throws, so the
// banner falls back to the fixed picture. Picture names are checked (letters, digits, dot, dash,
// underscore, no folder parts) before they become file paths. `clear()` removes the note FIRST,
// then the pictures, so a half-finished clear still leaves nothing readable.
import Foundation

public struct TopShelfStore: @unchecked Sendable {
    /// The App Group id. Must match both entitlements files and be registered with Apple (D-045).
    public static let appGroupID = "group.app.ihymns.tv"
    static let fileName = "top-shelf.json"
    static let picturesFolder = "top-shelf-pictures"

    private let folder: URL?

    /// - Parameter folder: the shared folder; nil means "no shared folder", where everything is a no-op.
    public init(folder: URL?) { self.folder = folder }

    /// The real shared folder, or a store that does nothing when the App Group is not available.
    /// Only the Apple TV has a Top Shelf, so every other platform (and every test host) gets a store that does
    /// nothing and never touches a group container.
    public static func live() -> TopShelfStore {
        #if os(tvOS)
        return TopShelfStore(folder: FileManager.default.containerURL(forSecurityApplicationGroupIdentifier: appGroupID))
        #else
        return TopShelfStore(folder: nil)
        #endif
    }

    public var isAvailable: Bool { folder != nil }
    var noteURL: URL? { folder?.appendingPathComponent(Self.fileName) }
    var picturesURL: URL? { folder?.appendingPathComponent(Self.picturesFolder, isDirectory: true) }

    public func read() -> TopShelfSnapshot? {
        guard let url = noteURL, let data = try? Data(contentsOf: url), data.count < 1_000_000 else { return nil }
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .secondsSince1970
        return try? decoder.decode(TopShelfSnapshot.self, from: data)
    }

    public func write(_ snapshot: TopShelfSnapshot) throws {
        guard let url = noteURL else { return }
        let encoder = JSONEncoder()
        encoder.dateEncodingStrategy = .secondsSince1970
        try encoder.encode(snapshot).write(to: url, options: .atomic)
    }

    /// Saves one picture; returns false if the name is not a plain file name or nothing could be written.
    @discardableResult
    public func writePicture(_ data: Data, named name: String) -> Bool {
        guard Self.isPlainFileName(name), let dir = picturesURL else { return false }
        do {
            try FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
            try data.write(to: dir.appendingPathComponent(name), options: .atomic)
            return true
        } catch { return false }
    }

    /// The file for a picture the note names, only if the name is plain and the file exists.
    public func pictureURL(named name: String) -> URL? {
        guard Self.isPlainFileName(name), let url = picturesURL?.appendingPathComponent(name),
              FileManager.default.fileExists(atPath: url.path) else { return nil }
        return url
    }

    /// Deletes pictures the current note no longer names.
    public func prunePictures(keeping names: Set<String>) {
        guard let dir = picturesURL,
              let files = try? FileManager.default.contentsOfDirectory(atPath: dir.path) else { return }
        for file in files where !names.contains(file) {
            try? FileManager.default.removeItem(at: dir.appendingPathComponent(file))
        }
    }

    /// Removes the note, then the pictures. Safe to call when nothing exists.
    public func clear() {
        if let note = noteURL { try? FileManager.default.removeItem(at: note) }
        if let dir = picturesURL { try? FileManager.default.removeItem(at: dir) }
    }

    static func isPlainFileName(_ name: String) -> Bool {
        guard !name.isEmpty, name.count <= 80, name != ".", name != ".." else { return false }
        return name.unicodeScalars.allSatisfy {
            ($0.value >= 48 && $0.value <= 57) || ($0.value >= 65 && $0.value <= 90)
                || ($0.value >= 97 && $0.value <= 122) || $0 == "." || $0 == "-" || $0 == "_"
        }
    }
}
