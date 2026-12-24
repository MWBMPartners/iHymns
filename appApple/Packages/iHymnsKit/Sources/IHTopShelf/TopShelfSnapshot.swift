// TopShelfSnapshot.swift
// IHTopShelf
//
// ELI5: The small note the TV app leaves for the Apple TV home screen. It lists the songs to show
// on the big banner (today's song and what was shown last), by number and title only, plus the
// names of the pictures the app already drew. The banner reads the note; it never signs in, never
// asks the internet, and never decides what anyone may see.
//
// DETAILED: H2 (#2344, D-045, rule #57). The app writes this ONLY for the public-domain scope, and
// only with songs that were in the list the server already filtered for that reader, so the whole
// room can see it. It records its scope and the day it was written. The reader (`usable(...)`)
// ignores the whole note when the scope is wrong, the version is unknown or it is too old, and
// drops Song of the Day when that is not today's. Foundation only: this module is imported by the
// extension, which must stay free of the sign-in, Keychain and network modules.
import Foundation

public struct TopShelfSnapshot: Codable, Equatable, Sendable {
    /// One song tile. `picture` is a plain file name inside the shared pictures folder.
    public struct Entry: Codable, Equatable, Sendable {
        public let songId: String
        public let title: String
        public let caption: String
        public let picture: String

        public init(songId: String, title: String, caption: String, picture: String) {
            self.songId = songId
            self.title = title
            self.caption = caption
            self.picture = picture
        }
    }

    /// Bumped when the shape changes; a reader that does not know the number ignores the note.
    public static let currentVersion = 1
    /// The only scope the app ever writes (the banner is seen by everyone in the room).
    public static let publicDomainScope = "public-domain"
    /// A note older than this is ignored (the app has not been opened for a long time).
    public static let maxAge: TimeInterval = 14 * 24 * 60 * 60
    /// Limits so a damaged or hostile file cannot make the banner huge.
    public static let maxContinueEntries = 8

    public let version: Int
    public let scope: String
    public let writtenAt: Date
    /// "yyyy-MM-dd" in the TV's own calendar on the day Song of the Day was chosen.
    public let songOfTheDayDay: String?
    public let songOfTheDay: Entry?
    public let continueEntries: [Entry]

    public init(
        scope: String, writtenAt: Date, songOfTheDay: Entry?, songOfTheDayDay: String?,
        continueEntries: [Entry], version: Int = TopShelfSnapshot.currentVersion
    ) {
        self.version = version
        self.scope = scope
        self.writtenAt = writtenAt
        self.songOfTheDay = songOfTheDay
        self.songOfTheDayDay = songOfTheDayDay
        self.continueEntries = continueEntries
    }

    /// The day as written in the note: "2026-12-24".
    public static func dayStamp(_ date: Date, calendar: Calendar = .current) -> String {
        let parts = calendar.dateComponents([.year, .month, .day], from: date)
        return String(format: "%04d-%02d-%02d", parts.year ?? 0, parts.month ?? 0, parts.day ?? 0)
    }

    /// What the banner may show right now, or nil if it should show the fixed picture instead.
    public struct Usable: Equatable, Sendable {
        public let songOfTheDay: Entry?
        public let continueEntries: [Entry]
    }

    /// - Parameter expectedScope: what THIS build may show (the extension's own build setting).
    public func usable(
        expectedScope: String = TopShelfSnapshot.publicDomainScope,
        now: Date = Date(), calendar: Calendar = .current
    ) -> Usable? {
        guard version == Self.currentVersion, scope == expectedScope else { return nil }
        let age = now.timeIntervalSince(writtenAt)
        guard age <= Self.maxAge, age >= -86_400 else { return nil }
        let today = songOfTheDayDay == Self.dayStamp(now, calendar: calendar) ? songOfTheDay : nil
        let continues = Array(continueEntries.prefix(Self.maxContinueEntries))
        guard today != nil || !continues.isEmpty else { return nil }
        return Usable(songOfTheDay: today, continueEntries: continues)
    }
}
