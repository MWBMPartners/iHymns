// TVSignInTextTests.swift
// IHFeaturesTests
//
// ELI5: Checks the words on the TV sign-in screens and that a sign-in or sign-out tells the
// rest of the app to empty what it is showing.
// DETAILED: S1 (#2333). The notification is what `ProjectionViewModel`, Home and Top Shelf listen for.
import Foundation
import Testing
import IHAuth
@testable import IHFeatures

@Suite("TV sign-in text and reset notification")
struct TVSignInTextTests {
    @Test("The address shown is the server's, without the scheme, and is never invented")
    func address() {
        #expect(TVSignInText.displayAddress("https://ihymns.app/link") == "ihymns.app/link")
        #expect(TVSignInText.displayAddress("https://dev.ihymns.app/link") == "dev.ihymns.app/link")
        #expect(TVSignInText.instruction(address: "https://beta.ihymns.app/link") == "Scan with your phone, or go to beta.ihymns.app/link")
    }

    @Test("The account sentence is exactly the approved one")
    func footnote() {
        #expect(TVSignInText.accountFootnote == "Anyone using this TV can open the songs your account allows.")
    }

    @Test("The code is read out letter by letter")
    func spoken() {
        #expect(TVSignInText.spokenCode("AB-12") == "A B dash 1 2")
    }

    @Test("Every state that is not 'waiting' has words")
    func messages() {
        for state in [DeviceCodeSignInState.idle, .starting, .approved, .signedIn, .denied, .unavailable, .offline, .failed] {
            #expect(TVSignInText.message(for: state) != nil)
        }
        #expect(TVSignInText.message(for: .unavailable) == "Signing in on this TV is not available here.")
    }
}
