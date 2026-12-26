// AccountExportFile.swift
// IHFeatures
//
// ELI5: Makes the "Download my data" file in a private temporary folder, tells whether the site had to cut
// anything short, and removes the file again. It does the file work only; the screens decide what to show.
//
// DETAILED: #2300 phase A4 (mirrors web "Your data", rule #54). The server's `account_export` answers with one
// JSON file of up to 32 MiB (`ACCOUNT_EXPORT_MAX_BYTES`-style cap in `includes/account_export.php`). This file:
//  - refuses anything above that cap, so the app never holds or writes more than the server promises;
//  - holds the downloaded bytes only inside `prepare` (they are written out and let go before it returns);
//  - writes into its own folder named `ihymns-account-export-<random>` under the temporary directory, with a
//    clear file name, and removes the whole folder through `remove(_:)`. Every path that ends the screen calls
//    it (share finished, share cancelled, save panel done, a failed write, the screen going away), and
//    `sweepStale()` clears anything an earlier crash left behind;
//  - reads the server's "truncated" marks by looking for the exact text `"truncated":true`. A JSON string
//    cannot contain an unescaped quote, so a person's own words can never forge it.
// It never touches the Keychain or the sign-in.
import Foundation

/// Why a download could not be prepared, apart from the server saying no (that is an `APIError`).
enum AccountExportError: Error, Equatable {
    /// The file is bigger than the 32 MiB the server promises, so it is not written.
    case tooLarge
    /// The temporary file could not be written.
    case couldNotWrite
}

/// A prepared file, waiting to be shared or saved. `directory` holds `url` and nothing else.
struct PreparedAccountExport: Equatable, Sendable {
    let url: URL
    let directory: URL
    /// True when at least one table was cut short by the server.
    let truncated: Bool
    let byteCount: Int
}

enum AccountExportFile {
    /// The largest file the app will accept: 32 MiB, the same as `ACCOUNT_EXPORT_MAX_BYTES` on the server.
    static let maxBytes = 32 * 1024 * 1024

    /// Every folder this feature makes starts with this, so a leftover one can be recognised and removed.
    static let folderPrefix = "ihymns-account-export-"

    /// `ihymns-account-export-YYYYMMDD.json`, the name the website uses (date in UTC).
    static func fileName(now: Date = Date()) -> String {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = TimeZone(identifier: "UTC") ?? .gmt
        let c = calendar.dateComponents([.year, .month, .day], from: now)
        return String(format: "ihymns-account-export-%04d%02d%02d.json", c.year ?? 0, c.month ?? 0, c.day ?? 0)
    }

    /// True when the file carries at least one `"truncated":true` mark.
    static func isMarkedTruncated(_ data: Data) -> Bool {
        data.range(of: Data("\"truncated\":true".utf8)) != nil
    }

    /// Fetches the file with `fetch`, checks the cap, and writes it into a fresh private folder.
    /// The downloaded bytes are not kept: they go out of scope when this returns.
    static func prepare(
        fetch: @Sendable () async throws -> Data,
        in parent: URL = FileManager.default.temporaryDirectory,
        now: Date = Date()
    ) async throws -> PreparedAccountExport {
        sweepStale(in: parent)
        let data = try await fetch()
        guard data.count <= maxBytes else { throw AccountExportError.tooLarge }
        let truncated = isMarkedTruncated(data)
        let directory = parent.appendingPathComponent(folderPrefix + UUID().uuidString, isDirectory: true)
        let url = directory.appendingPathComponent(fileName(now: now), isDirectory: false)
        do {
            try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: false)
            var options: Data.WritingOptions = [.atomic]
            #if os(iOS) || os(visionOS)
            options.insert(.completeFileProtection)
            #endif
            try data.write(to: url, options: options)
        } catch {
            try? FileManager.default.removeItem(at: directory)
            throw AccountExportError.couldNotWrite
        }
        return PreparedAccountExport(url: url, directory: directory, truncated: truncated, byteCount: data.count)
    }

    /// Removes the prepared file and its folder. Safe to call twice, and when nothing was ever written.
    static func remove(_ prepared: PreparedAccountExport?) {
        guard let prepared else { return }
        try? FileManager.default.removeItem(at: prepared.directory)
    }

    /// Removes any folder this feature left behind in `parent` (for example after a crash).
    static func sweepStale(in parent: URL = FileManager.default.temporaryDirectory) {
        let names = (try? FileManager.default.contentsOfDirectory(atPath: parent.path)) ?? []
        for name in names where name.hasPrefix(folderPrefix) {
            try? FileManager.default.removeItem(at: parent.appendingPathComponent(name, isDirectory: true))
        }
    }
}
