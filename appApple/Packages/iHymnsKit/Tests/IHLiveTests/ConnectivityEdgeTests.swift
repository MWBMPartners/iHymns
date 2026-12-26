// ConnectivityEdgeTests.swift
// IHLiveTests
//
// ELI5: Checks the rule for "the connection came back": only a change from unusable to usable counts, and the first
// report after starting never counts.
import Testing
@testable import IHLive

@Suite("Connectivity edge")
struct ConnectivityEdgeTests {
    /// Feeds the reports in order and returns, for each, whether it counted as "the connection came back".
    private func run(_ reports: [Bool]) -> [Bool] {
        var edge = ConnectivityEdge()
        return reports.map { edge.update(usable: $0) }
    }

    @Test("the first report never counts, a return from unusable does")
    func edges() {
        #expect(run([true, true, false, false, true, true]) == [false, false, false, false, true, false])
    }

    @Test("starting without a connection and then getting one counts")
    func startsOffline() {
        #expect(run([false, true]) == [false, true])
    }
}
