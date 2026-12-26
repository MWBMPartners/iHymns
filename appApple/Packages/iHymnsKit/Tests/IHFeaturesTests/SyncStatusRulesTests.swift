// SyncStatusRulesTests.swift
// IHFeaturesTests
//
// ELI5: Checks the plain words of the sync status line, when the "Saving is paused" banner shows, how failures are told
// apart, and when the "add this device's items?" question is asked.
//
// DETAILED: #2300 phase A6. Pure tables (no network, no clock): `SyncStatusRules`, `SyncFailureKind` and `MergeAskRules`.
import Foundation
import Testing
@testable import IHAPI
@testable import IHFeatures

@Suite("Sync status rules (A6)")
struct SyncStatusRulesTests {
    private let now = Date(timeIntervalSince1970: 1_000_000)

    private func line(
        signedIn: Bool = true, failure: SyncFailureKind? = nil, paused: Bool = false, waiting: Int = 0, last: Date? = nil
    ) -> SyncLine {
        SyncStatusRules.derive(signedIn: signedIn, failure: failure, writesPaused: paused, waiting: waiting, lastSuccessAt: last, now: now)
    }

    @Test("Nothing is shown when signed out, whatever else is true")
    func hiddenWhenSignedOut() {
        let result = line(signedIn: false, failure: .other, paused: true, waiting: 3)
        #expect(result.state == .hidden && result.text.isEmpty && result.bannerText == nil && result.waiting == 0)
    }

    @Test("The order is offline, problem, waiting, synced, idle")
    func order() {
        #expect(line(failure: .offline, waiting: 2, last: now).text == "Offline")
        #expect(line(failure: .other, waiting: 2, last: now).state == .problem)
        #expect(line(failure: .other).showsRetry)
        #expect(line(failure: .signedOut).text == "Couldn't sync. Please sign in again.")
        #expect(line(failure: .signedOut).showsRetry == false)
        #expect(line(waiting: 1).text == "1 change waiting")
        #expect(line(waiting: 3).text == "3 changes waiting")
        #expect(line(waiting: 3, last: now).state == .waiting)
        #expect(line(last: now.addingTimeInterval(-120)).text == "Synced 2 min ago")
        #expect(line().text == "Not synced yet" && line().state == .idle)
    }

    @Test("Only an explicit pause shows the banner, beside any state")
    func banner() {
        #expect(line(paused: true).bannerText == SyncStatusRules.pausedBanner)
        #expect(line(paused: true, waiting: 2).bannerText == SyncStatusRules.pausedBanner)
        #expect(line(failure: .other, paused: true).bannerText == SyncStatusRules.pausedBanner)
        #expect(line(paused: false, waiting: 2).bannerText == nil)
        #expect(SyncStatusRules.pausedBanner == "Saving is paused. Your changes are kept on this device.")
    }

    @Test("While paused, waiting changes do not offer a Retry that could not send (Check Again is on the banner)")
    func noRetryWhilePaused() {
        #expect(line(paused: true, waiting: 2).showsRetry == false)
        #expect(line(paused: false, waiting: 2).showsRetry)
    }

    @Test("Time wording: just now, minutes, hours, days; a negative time reads just now")
    func ago() {
        #expect(SyncStatusRules.formatAgo(-5) == "just now")
        #expect(SyncStatusRules.formatAgo(59) == "just now")
        #expect(SyncStatusRules.formatAgo(60) == "1 min ago")
        #expect(SyncStatusRules.formatAgo(3_600) == "1 hour ago")
        #expect(SyncStatusRules.formatAgo(7_200) == "2 hours ago")
        #expect(SyncStatusRules.formatAgo(86_400) == "1 day ago")
        #expect(SyncStatusRules.formatAgo(.nan) == "just now")
    }

    @Test("VoiceOver is told only when the STATE changes, never for the first drawing or for idle")
    func announcements() {
        let waiting2 = line(waiting: 2)
        #expect(SyncStatusRules.announcement(from: nil, to: waiting2) == nil)
        #expect(SyncStatusRules.announcement(from: waiting2, to: line(waiting: 3)) == nil)
        #expect(SyncStatusRules.announcement(from: waiting2, to: line(failure: .offline)) == "Offline")
        #expect(SyncStatusRules.announcement(from: waiting2, to: line()) == nil)
    }

    @Test("Failures are read by status plus reason word, never by the server's sentence")
    func failureKinds() {
        #expect(SyncFailureKind(APIError.offline) == .offline)
        #expect(SyncFailureKind(APIError.server(status: 409, message: "account_writes_off_here")) == .paused)
        #expect(SyncFailureKind(APIError.server(status: 409, message: "something_else")) == .other)
        #expect(SyncFailureKind(APIError.server(status: 500, message: "account_writes_off_here")) == .other)
        #expect(SyncFailureKind(APIError.server(status: 409, message: "Saving is paused")) == .other)
        #expect(SyncFailureKind(APIError.unauthorized) == .signedOut)
        #expect(SyncFailureKind(APIError.maintenance(retryAfterSeconds: nil)) == .other)
    }
}

@Suite("Ask before merging rules (A6)")
struct MergeAskRulesTests {
    @Test("The question says what is on the device in plain words")
    func wording() {
        #expect(MergeAskRules.message(favorites: 12, setlists: 2) == "This device has 12 favourites and 2 set lists that aren't in your account. Add them?")
        #expect(MergeAskRules.message(favorites: 0, setlists: 1) == "This device has 1 set list that isn't in your account. Add it?")
        #expect(MergeAskRules.message(favorites: 1, setlists: 0) == "This device has 1 favourite that isn't in your account. Add it?")
        #expect(MergeAskRules.message(favorites: 0, setlists: 0).isEmpty)
    }

    @Test("When to ask: items that are not yet this person's, never when there are none or they are already theirs")
    func whenToAsk() {
        func ask(owner: Int?, open: Int? = nil, interactive: Bool, fav: Int = 0, lists: Int = 1) -> Bool {
            MergeAskRules.mustAsk(userId: 7, owner: owner, askOpenFor: open, interactive: interactive, favorites: fav, setlists: lists)
        }
        #expect(ask(owner: nil, interactive: true))                          // signed in just now with items nobody has claimed
        #expect(ask(owner: nil, interactive: false) == false)                // a silent start-up sign-in: the person is already using the app
        #expect(ask(owner: nil, open: 7, interactive: false))                // an unanswered question survives a restart
        #expect(ask(owner: 7, interactive: true) == false)                   // already this person's
        #expect(ask(owner: 7, open: 7, interactive: true) == false)
        #expect(ask(owner: 3, interactive: false))                           // another person's items are never claimed silently
        #expect(ask(owner: nil, interactive: true, fav: 0, lists: 0) == false)
        #expect(ask(owner: nil, interactive: true, fav: 2, lists: 0))
    }

    @Test("Neither choice is destructive: both buttons say so, and the words match the web's")
    func choices() {
        #expect(MergeAskRules.addLabel == "Add to My Account")
        #expect(MergeAskRules.keepLabel == "Keep Only on This Device")
        #expect(MergeAskRules.addHint.contains("Nothing is removed"))
        #expect(MergeAskRules.keepHint.contains("come back when you sign out"))
    }
}
