// ContentProvider.swift
// iHymnsTopShelf (tvOS Top Shelf extension)
//
// ELI5: The big banner Apple TV shows above the app row while the iHymns icon is highlighted. It lists
// Song of the Day and what was shown last on this TV. If anything is missing, wrong or old, it says
// nothing and Apple TV shows today's fixed picture instead.
//
// DETAILED: H2 (#2344, D-045, rule #57). This extension imports ONLY `TVServices` and `IHTopShelf`
// (Foundation). It has no sign-in, no Keychain and no network: it reads the small note the app left in
// the shared App Group and trusts nothing but its shape. It ignores the note when its scope is not this
// build's own (`IHContentScope`), when it is old, or when Song of the Day is not today's. A tile opens
// `ihymns://song/<id>`; the app checks the viewer may see that song again before projecting it.
import IHTopShelf
import TVServices

final class ContentProvider: TVTopShelfContentProvider {
    override func loadTopShelfContent(completionHandler: @escaping @Sendable ((any TVTopShelfContent)?) -> Void) {
        completionHandler(Self.content(store: .live(), scope: Self.ownScope, now: Date()))
    }

    /// This build's own content scope (the same build setting the app carries); missing means public-domain.
    private static var ownScope: String {
        (Bundle.main.object(forInfoDictionaryKey: "IHContentScope") as? String).flatMap { $0.isEmpty ? nil : $0 }
            ?? TopShelfSnapshot.publicDomainScope
    }

    static func content(store: TopShelfStore, scope: String, now: Date) -> (any TVTopShelfContent)? {
        guard let usable = store.read()?.usable(expectedScope: scope, now: now) else { return nil }
        var sections: [TVTopShelfItemCollection<TVTopShelfSectionedItem>] = []
        if let today = usable.songOfTheDay, let item = item(for: today, store: store) {
            let section = TVTopShelfItemCollection(items: [item])
            section.title = "Song of the Day"
            sections.append(section)
        }
        let continues = usable.continueEntries.compactMap { item(for: $0, store: store) }
        if !continues.isEmpty {
            let section = TVTopShelfItemCollection(items: continues)
            section.title = "Continue"
            sections.append(section)
        }
        return sections.isEmpty ? nil : TVTopShelfSectionedContent(sections: sections)
    }

    /// A tile only if its picture exists and its link is a plain song link; otherwise it is left out.
    private static func item(for entry: TopShelfSnapshot.Entry, store: TopShelfStore) -> TVTopShelfSectionedItem? {
        guard let picture = store.pictureURL(named: entry.picture), let link = TopShelfLink.url(forSong: entry.songId) else { return nil }
        let item = TVTopShelfSectionedItem(identifier: entry.songId)
        item.title = entry.title
        item.imageShape = .hdtv
        item.setImageURL(picture, for: .screenScale1x)
        item.setImageURL(picture, for: .screenScale2x)
        item.displayAction = TVTopShelfAction(url: link)
        item.playAction = TVTopShelfAction(url: link)
        return item
    }
}
