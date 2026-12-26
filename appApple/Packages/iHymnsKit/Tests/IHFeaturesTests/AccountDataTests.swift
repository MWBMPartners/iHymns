// AccountDataTests.swift
// IHFeaturesTests
//
// ELI5: Checks the "Download my data" file handling (size cap, truncated mark, temporary file removed) and the
// words for the data and requests screens.
//
// DETAILED: #2300 phase A4. No network and no Keychain (rule #60): the download is a closure that returns bytes.
// Run only through `bash appApple/Scripts/swift-test-isolated.sh --filter AccountDataTests`.
import Foundation
import Testing
import IHAPI
@testable import IHFeatures
@testable import IHModels

@Suite("Account data (A4)", .serialized)
struct AccountDataTests {
    private func scratch() throws -> URL {
        let url = FileManager.default.temporaryDirectory.appendingPathComponent("ihymns-test-\(UUID().uuidString)", isDirectory: true)
        try FileManager.default.createDirectory(at: url, withIntermediateDirectories: true)
        return url
    }

    @Test("the file name is the website's, dated in UTC")
    func fileName() {
        let date = Date(timeIntervalSince1970: 1_798_243_200) // 2026-12-26 00:00:00 UTC
        #expect(AccountExportFile.fileName(now: date) == "ihymns-account-export-20261226.json")
    }

    @Test("a truncated mark is read; a person's own words cannot forge it")
    func truncatedMark() {
        #expect(AccountExportFile.isMarkedTruncated(Data(#"{"rows":[],"truncated":true}"#.utf8)))
        #expect(!AccountExportFile.isMarkedTruncated(Data(#"{"rows":[],"truncated":false}"#.utf8)))
        // A person's text is escaped in JSON, so quotes inside it carry a backslash.
        #expect(!AccountExportFile.isMarkedTruncated(Data(#"{"details":"\"truncated\":true"}"#.utf8)))
    }

    @Test("prepare writes the file, then remove deletes the folder")
    func writeAndRemove() async throws {
        let parent = try scratch()
        defer { try? FileManager.default.removeItem(at: parent) }
        let prepared = try await AccountExportFile.prepare(fetch: { Data(#"{"a":1,"truncated":true}"#.utf8) }, in: parent)
        #expect(FileManager.default.fileExists(atPath: prepared.url.path))
        #expect(prepared.truncated)
        #expect(prepared.url.deletingLastPathComponent() == prepared.directory)
        #expect(prepared.directory.lastPathComponent.hasPrefix(AccountExportFile.folderPrefix))
        AccountExportFile.remove(prepared)
        #expect(!FileManager.default.fileExists(atPath: prepared.directory.path))
        AccountExportFile.remove(prepared) // twice is fine
        AccountExportFile.remove(nil)
    }

    @Test("a file over 32 MiB is refused and nothing is left behind")
    func tooLarge() async throws {
        let parent = try scratch()
        defer { try? FileManager.default.removeItem(at: parent) }
        do {
            _ = try await AccountExportFile.prepare(fetch: { Data(count: AccountExportFile.maxBytes + 1) }, in: parent)
            Issue.record("expected tooLarge")
        } catch let error as AccountExportError {
            #expect(error == .tooLarge)
        }
        let left = try FileManager.default.contentsOfDirectory(atPath: parent.path)
        #expect(left.isEmpty)
    }

    @Test("a failed download leaves nothing behind, and the error is passed on")
    func failedFetch() async throws {
        let parent = try scratch()
        defer { try? FileManager.default.removeItem(at: parent) }
        do {
            _ = try await AccountExportFile.prepare(fetch: { throw APIError.rateLimited(retryAfterSeconds: nil) }, in: parent)
            Issue.record("expected an error")
        } catch let error as APIError {
            #expect(AccountRefusal(error).status == 429)
        }
        #expect(try FileManager.default.contentsOfDirectory(atPath: parent.path).isEmpty)
    }

    @Test("a file the folder cannot take is reported and cleaned up")
    func couldNotWrite() async throws {
        let parent = try scratch().appendingPathComponent("missing", isDirectory: true) // does not exist
        do {
            _ = try await AccountExportFile.prepare(fetch: { Data("{}".utf8) }, in: parent)
            Issue.record("expected couldNotWrite")
        } catch let error as AccountExportError {
            #expect(error == .couldNotWrite)
        }
    }

    @Test("sweepStale removes only this feature's leftover folders")
    func sweep() throws {
        let parent = try scratch()
        defer { try? FileManager.default.removeItem(at: parent) }
        let stale = parent.appendingPathComponent(AccountExportFile.folderPrefix + "old", isDirectory: true)
        let other = parent.appendingPathComponent("something-else", isDirectory: true)
        try FileManager.default.createDirectory(at: stale, withIntermediateDirectories: true)
        try FileManager.default.createDirectory(at: other, withIntermediateDirectories: true)
        AccountExportFile.sweepStale(in: parent)
        #expect(!FileManager.default.fileExists(atPath: stale.path))
        #expect(FileManager.default.fileExists(atPath: other.path))
    }

    @Test("download refusals are worded from the status")
    func downloadWords() {
        func words(_ s: Int?) -> String { AccountDataMessages.downloadFailure(AccountRefusal(status: s, reason: nil)) }
        #expect(words(nil).contains("offline"))
        #expect(words(401).contains("no longer signed in"))
        #expect(words(429).contains("wait an hour"))
        #expect(words(503).contains("could not be built"))
        #expect(words(500).contains("could not be downloaded"))
        let sentence = APIError.server(status: 429, message: "You have asked for your data too often.")
        #expect(AccountDataMessages.downloadFailure(AccountRefusal(sentence)).contains("wait an hour"))
    }

    @Test("requests wording and status words")
    func requestWords() {
        #expect(AccountDataMessages.requestsFailure(AccountRefusal(status: 401, reason: nil)).contains("Sign in again"))
        #expect(AccountDataMessages.requestsFailure(AccountRefusal(status: 429, reason: nil)).contains("Too many"))
        #expect(AccountDataMessages.statusLabel(.unknown("whatever the server says")) == "Unknown")
        #expect(AccountDataMessages.statusLabel(.added) == "Added")
        let added = MySongRequest(id: 1, title: "T", status: .added, resolvedSongId: "MP-1", canOpenSong: true)
        #expect(AccountDataMessages.statusExplanation(added).contains("now in the collection"))
        let unknown = MySongRequest(id: 2, title: "T", status: .unknown("x"))
        #expect(AccountDataMessages.statusExplanation(unknown).isEmpty)
    }
}
