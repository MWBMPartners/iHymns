// AppRootViewModel+ContentScope.swift
//
// ELI5: When the public-domain rule is on, the server says whether this reader is "public-domain"
// (sees only confirmed public-domain songs) or "licensed" (sees everything). If that answer
// changes, or a licensed reader signs out, everything this device kept for the other kind of
// reader is emptied: saved songs, downloaded files, the cached song list, recently viewed, and
// the Spotlight search index. Then the song list is fetched again, so only what the server now
// serves is held. (#2280, D-017; plan section 5 part 5.)
//
// Handoff: the Handoff activity is not stored. It exists only while a song screen is showing and
// carries just a web address, so there is nothing to empty.
import Foundation
import IHAPI
import IHModels
import IHPersistence
import IHAppSupport
import IHTopShelf

extension Notification.Name {
    /// Posted (on the main actor) whenever what this device may show changed: a sign-in, a sign-out,
    /// or the server's content scope. `userInfo[ContentScopeReset.reasonKey]` is a `ContentScopeReset.Reason`
    /// raw value. Whatever holds songs on screen or ready (the projected song, prepared songs, the
    /// frozen picture, Home, Top Shelf) listens and empties itself; after `signedIn` it may try a song
    /// that was blocked again. (S1, #2333.)
    public static let ihContentScopeDidReset = Notification.Name("app.ihymns.contentScopeDidReset")
}

/// The vocabulary of `.ihContentScopeDidReset`.
public enum ContentScopeReset {
    public static let reasonKey = "reason"
    public enum Reason: String, Sendable {
        case signedIn, signedOut, scopeChanged
    }

    /// Posts the notification.
    @MainActor
    static func post(_ reason: Reason, on center: NotificationCenter) {
        // H2 (#2344): the Top Shelf banner is seen by the whole room, so it is emptied before anything else hears of the change.
        TopShelfClearing.clearNow()
        center.post(name: .ihContentScopeDidReset, object: nil, userInfo: [reasonKey: reason.rawValue])
    }
}

extension AppRootViewModel {
    /// Compares the server's answer with the last one remembered and empties everything saved for
    /// the other kind of reader when it changed. `nil` (rule off) changes nothing. A first answer of
    /// "public-domain" empties too (#2580): what is on the device may have been fetched while the rule
    /// was off, with every song in it, and there is no record to say otherwise.
    func applyContentScope(_ scope: ContentScope?, memory: ContentScopeMemory? = nil) async {
        let memory = memory ?? contentScopeMemory
        let decision = ContentScopeChange.decide(previous: memory.load(), next: scope)
        let empties = decision == .clear || (decision == .remember && scope == .publicDomain)
        if empties {
            TopShelfClearing.clearNow() // H2: before anything else is emptied
            await clearContentScopedLocalData()
        }
        if decision != .none, let scope {
            memory.save(scope)
        }
        if empties {
            // Hold only what the server now serves this reader.
            await loadCatalogue()
        }
    }

    /// THE launch rule (#2602, D-257): what may this reader see is ignored until the app knows who is
    /// signed in. The launch `app_status` is read first (it carries the device sign-in switch), so its
    /// answer is a signed-out one. Signed out for certain: act on it now. Otherwise (signed in, or the
    /// saved sign-in could not be read): drop it; a sign-in asks again with the sign-in attached.
    func settleLaunchContentScope(signedOut: Bool) async {
        if signedOut {
            await applyContentScope(appStatus?.contentScope)
        } else {
            appStatus = appStatus?.withoutContentScope()
        }
    }

    /// Re-reads `app_status` (now with the sign-in attached, if any) and applies the answer. Called
    /// after a sign-in, because the answer depends on who is asking.
    func refreshContentScope() async {
        let session = syncMonitor.sessionNumber
        guard let status = try? await apiClient.appStatus() else { return }
        guard session == syncMonitor.sessionNumber else { return }
        appStatus = status
        await applyContentScope(status.contentScope)
        // S1 (#2333): the TV may be showing a "sign in" notice for a song; tell it to try again.
        ContentScopeReset.post(.signedIn, on: contentScopeCenter)
    }

    /// Sign-out (also a rejected sign-in and account deletion). Whoever uses this device next may be
    /// unlicensed (rule 57), and saved songs must not be lost for nothing (D-252):
    /// - heard `.licensed`: everything saved for a licensed reader goes at once;
    /// - remembered `.publicDomain` and never heard otherwise: the word is KEPT, so the next
    ///   "public-domain" answer is no change and saved songs and recently viewed stay;
    /// - otherwise the word is forgotten and the server asked again before sign-out finishes.
    func clearContentScopeAtSignOut(memory: ContentScopeMemory? = nil) async {
        let memory = memory ?? contentScopeMemory
        TopShelfClearing.clearNow() // H2: first thing, before the sign-out finishes its cleaning
        // Whether any screen had asked for the song list (if none had, there is nothing to refill).
        var listWasAskedFor = true
        if case .idle = catalogueLoadState { listWasAskedFor = false }
        let asksBefore = catalogueWork.asks
        let remembered = memory.load()
        // The live answer too: a later status read can hear of a licence without remembering it.
        let heardLicensed = remembered == .licensed || appStatus?.contentScope == .licensed
        let keepsWord = remembered == .publicDomain && !heardLicensed
        if heardLicensed {
            await clearContentScopedLocalData(post: false)
        } else {
            // The app may not have heard that the account was licensed, so the list and Spotlight
            // are emptied at every sign-out (#2580).
            await forgetStoredSongList()
        }
        if !keepsWord { memory.forget() }
        // Always (#2580): the list in memory was filtered for the account that just left.
        await discardCatalogue()
        // Always: the song on screen may be there only because of the account that just left.
        ContentScopeReset.post(.signedOut, on: contentScopeCenter)
        // Awaited, so any clearing it causes is over before the person saves anything new (D-252).
        if !keepsWord { await askContentScopeAfterSignOut(memory: memory) }
        // Fetch again as the reader now is. The list itself is not awaited.
        // A screen may also have asked while the clearing ran; its answer was thrown away (#2580).
        if listWasAskedFor || catalogueWork.asks != asksBefore { startCatalogueLoad() }
    }

    /// Asks which kind of reader the signed-out person is. "public-domain" with nothing remembered
    /// empties the device once, now. A failed read (offline) leaves nothing remembered, so the next
    /// answer that does arrive empties it then, including anything saved in between.
    private func askContentScopeAfterSignOut(memory: ContentScopeMemory) async {
        let session = syncMonitor.sessionNumber
        guard let status = try? await apiClient.appStatus() else { return }
        guard session == syncMonitor.sessionNumber else { return }
        appStatus = status
        guard let scope = status.contentScope else { return }
        if scope == .publicDomain, memory.load() == nil { await clearContentScopedLocalData() }
        memory.save(scope)
    }

    /// Empties every store that can hold song titles or words for the other kind of reader.
    func clearContentScopedLocalData(post: Bool = true) async {
        await discardCatalogue()
        try? await offlineStore.removeAllSavedSongs()
        try? await offlineStore.removeAllCachedMedia()
        recentlyViewedStore.clear()
        recentlyViewedSongs = recentlyViewedStore.load()
        await forgetStoredSongList()
        if post { ContentScopeReset.post(.scopeChanged, on: contentScopeCenter) }
    }

    /// Empties the song list kept on the device and in Spotlight.
    func forgetStoredSongList() async {
        await discardCatalogue()
        catalogueWork.storedListForgotten = true
        try? await offlineStore.removeAllSongSummaries()
        await spotlightIndexer.removeAll()
        // Again: a load begun while the two above were emptying may have read what they held.
        await discardCatalogue()
    }
}
