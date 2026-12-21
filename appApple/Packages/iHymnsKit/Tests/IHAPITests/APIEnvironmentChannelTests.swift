// APIEnvironmentChannelTests.swift
// IHAPITests
//
// ELI5: Proves each release channel word picks the right website, and that anything unknown picks the real site.
// Decision D-015, issue #2278.
import Testing
@testable import IHAPI

@Suite("APIEnvironment.forChannel (#2278)")
struct APIEnvironmentChannelTests {

    @Test("Each channel word picks its own site")
    func channelWords() {
        #expect(APIEnvironment.forChannel("alpha").baseURL.host == "dev.ihymns.app")
        #expect(APIEnvironment.forChannel("beta").baseURL.host == "beta.ihymns.app")
        #expect(APIEnvironment.forChannel("rc").baseURL.host == "rc.ihymns.app")
        #expect(APIEnvironment.forChannel("main").baseURL.host == "ihymns.app")
    }

    @Test("Missing, empty or unknown words fall back to the real site")
    func unknownFallsBackToLive() {
        #expect(APIEnvironment.forChannel(nil) == .prod)
        #expect(APIEnvironment.forChannel("") == .prod)
        #expect(APIEnvironment.forChannel("nightly") == .prod)
    }
}
