// TopShelfPublisher.swift
// IHFeatures
//
// ELI5: Writes the little note (and the tile pictures) the Apple TV home-screen banner reads, and
// wipes it the moment who-may-see-what changes. The banner is on the TV for everyone in the room,
// so it only ever lists songs that anybody may see.
//
// DETAILED: H2 (#2344, D-045, rule #57). `makeSnapshot` is pure: given the Home shelves (already
// filtered by the server for this reader) and the content scope the server last reported, it returns
// a note ONLY for `.publicDomain`; for a licensed reader or an unknown scope it returns nil and the
// publisher clears instead, so the banner shows today's fixed picture. Account history is never used
// (shelves are built with the "own TV" switch off). `TopShelfClearing.clearNow()` is the one call
// every scope change and sign-out makes BEFORE it completes (guard: tests/test-apple-top-shelf.js).
import Foundation
import IHModels
import IHTopShelf

#if canImport(TVServices) && os(tvOS)
import TVServices
#endif

/// The one call that empties the banner's note and pictures. Safe from anywhere, any thread.
public enum TopShelfClearing {
    /// Removes the note first, then the pictures, then tells the system to re-read.
    public static func clearNow(store: TopShelfStore = .live()) {
        store.clear()
        notifyChanged()
    }

    static func notifyChanged() {
        #if canImport(TVServices) && os(tvOS)
        TVTopShelfContentProvider.topShelfContentDidChange()
        #endif
    }
}

@MainActor
public final class TopShelfPublisher {
    /// Draws one tile picture (PNG data) for a song, or nil if it could not.
    typealias Renderer = @MainActor (_ tile: TVSongTile, _ book: TVBookTile?) -> Data?

    private let store: TopShelfStore
    private let scope: @MainActor () -> ContentScope?
    private let render: Renderer
    private let now: @MainActor () -> Date
    private let notify: @MainActor () -> Void

    init(
        store: TopShelfStore = .live(),
        scope: @escaping @MainActor () -> ContentScope? = { ContentScopeMemory().load() },
        render: @escaping Renderer = { tile, book in TopShelfArtwork.png(for: tile, book: book) },
        now: @escaping @MainActor () -> Date = { Date() },
        notify: @escaping @MainActor () -> Void = { TopShelfClearing.notifyChanged() }
    ) {
        self.store = store
        self.scope = scope
        self.render = render
        self.now = now
        self.notify = notify
    }

    /// The note for these shelves, or nil when nothing may be shown to the whole room.
    /// `pictureFor` turns a song into the picture file name that will be saved for it.
    nonisolated static func makeSnapshot(
        shelves: TVHomeShelves, scope: ContentScope?, now: Date, calendar: Calendar = .current
    ) -> TopShelfSnapshot? {
        guard scope == .publicDomain else { return nil }
        func entry(_ tile: TVSongTile) -> TopShelfSnapshot.Entry? {
            let id = tile.songId.rawValue
            guard TopShelfLink.url(forSong: id) != nil else { return nil }
            return TopShelfSnapshot.Entry(songId: id, title: tile.title, caption: tile.numberLabel, picture: "\(id).png")
        }
        let sotd = shelves.songOfTheDay.flatMap(entry)
        let continues = shelves.continueSongs.prefix(TopShelfSnapshot.maxContinueEntries).compactMap(entry)
        guard sotd != nil || !continues.isEmpty else { return nil }
        return TopShelfSnapshot(
            scope: TopShelfSnapshot.publicDomainScope, writtenAt: now,
            songOfTheDay: sotd, songOfTheDayDay: sotd == nil ? nil : TopShelfSnapshot.dayStamp(now, calendar: calendar),
            continueEntries: Array(continues)
        )
    }

    /// Writes (or clears) the note for what Home is showing right now. Failure of any kind leaves the
    /// banner on its fixed picture: the note is cleared rather than half-written.
    func publish(shelves: TVHomeShelves) {
        guard store.isAvailable else { return }
        guard let snapshot = Self.makeSnapshot(shelves: shelves, scope: scope(), now: now()) else {
            TopShelfClearing.clearNow(store: store)
            return
        }
        let tiles = [shelves.songOfTheDay].compactMap { $0 } + shelves.continueSongs
        var drawn = Set<String>()
        for tile in tiles {
            let name = "\(tile.songId.rawValue).png"
            guard !drawn.contains(name) else { continue }
            let book = shelves.books.first { $0.abbreviation == tile.songbookAbbreviation }
            if let data = render(tile, book), store.writePicture(data, named: name) { drawn.insert(name) }
        }
        // Only entries whose picture really exists go in the note.
        let kept = TopShelfSnapshot(
            scope: snapshot.scope, writtenAt: snapshot.writtenAt,
            songOfTheDay: snapshot.songOfTheDay.flatMap { drawn.contains($0.picture) ? $0 : nil },
            songOfTheDayDay: snapshot.songOfTheDayDay,
            continueEntries: snapshot.continueEntries.filter { drawn.contains($0.picture) }
        )
        guard kept.songOfTheDay != nil || !kept.continueEntries.isEmpty else {
            TopShelfClearing.clearNow(store: store)
            return
        }
        do {
            try store.write(kept)
            store.prunePictures(keeping: drawn)
            notify()
        } catch {
            TopShelfClearing.clearNow(store: store)
        }
    }
}
