// SetlistKeptCopySupport.swift
// IHFeatures
//
// ELI5: Small pieces both "Recently deleted" and "Earlier versions" use: showing a server time in the reader's
// own time zone, and showing the songs of a kept copy (a song the reader may not see says "Song not
// available" and shows no title).
//
// DETAILED: #2300 phase A5. The server's times are UTC text (`YYYY-MM-DD HH:MM:SS`); they are parsed once and
// drawn with the system's date style, which uses the viewer's own zone (rule #59 in spirit: the stored value
// stays UTC, only the screen converts). A song with `unavailable` set has a blank title from the server (the
// public-domain rule, #2280) and is never given one here.
#if os(iOS) || os(macOS) || os(visionOS)
import IHModels
import SwiftUI

enum KeptCopyTime {
    private static let parser: DateFormatter = {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone(identifier: "UTC")
        f.dateFormat = "yyyy-MM-dd HH:mm:ss"
        return f
    }()

    static func date(_ utcText: String) -> Date? { parser.date(from: utcText) }

    /// "Deleted 26 Dec 2026 at 09:30" in the reader's own zone, or a plain fallback if the time cannot be read.
    static func text(_ prefix: String, _ utcText: String) -> Text {
        guard let date = date(utcText) else { return Text("\(prefix) recently") }
        return Text("\(prefix) \(date, format: .dateTime.day().month().year().hour().minute())")
    }
}

/// The songs of one kept copy, in order, collapsed by default.
struct KeptSongsDisclosure: View {
    let name: String
    let songs: [KeptSetlistSong]

    var body: some View {
        DisclosureGroup("Songs") {
            if songs.isEmpty {
                Text("No songs").foregroundStyle(.secondary)
            } else {
                ForEach(Array(songs.enumerated()), id: \.offset) { _, song in
                    if song.unavailable {
                        Text(SetlistSafetyMessages.unavailableSong).foregroundStyle(.secondary)
                    } else {
                        Text(song.title)
                    }
                }
            }
        }
        .accessibilityLabel("Songs in \(name)")
        .accessibilityHint("Shows or hides the songs in this copy.")
    }
}
#endif
