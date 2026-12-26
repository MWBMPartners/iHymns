// AccountOnDeviceTests.swift
// IHPersistenceTests
//
// ELI5: Checks the record of which account is open on this device, and the three states the app can be in.
//
// DETAILED: #2300 step S3. Each test names the change that must turn it red (plan section 8).
import Foundation
import GRDB
import Testing
@testable import IHPersistence

@Suite("Account on device (#2300 S3)")
struct AccountOnDeviceTests {
    @Test("only one account is open at a time: the database refuses a second open row")
    func oneOpenAccountOnly() async throws {
        let store = try OfflineStore(path: nil)
        let first = try await store.openAccount(accountId: 1, signInMark: "m1")
        let second = try await store.openAccount(accountId: 2, signInMark: "m2")
        #expect(first.openId != second.openId)
        #expect(try await store.openAccount()?.accountId == 2)
        // Straight into the table, past the store's own closing step: the index alone must refuse it.
        let refused = await Task {
            do {
                try await store.dbQueue.write { database in
                    try AccountOnDeviceRecord(openId: "raw", accountId: 3, signInMark: "m3", openedAt: Date(), closedAt: nil).insert(database)
                }
                return false
            } catch { return true }
        }.value
        #expect(refused)
    }

    @Test("opening the account that is already open with the same mark keeps the same openId; a new mark gives a new one")
    func reopenKeepsOpenId() async throws {
        let store = try OfflineStore(path: nil)
        let a = try await store.openAccount(accountId: 1, signInMark: "m1")
        let again = try await store.openAccount(accountId: 1, signInMark: "m1")
        #expect(a.openId == again.openId)
        let newMark = try await store.openAccount(accountId: 1, signInMark: "m2")
        #expect(newMark.openId != a.openId)
    }

    @Test("an offline launch opens the right account by its sign-in mark, and any other mark is connecting")
    func offlineLaunchUsesMark() async throws {
        let store = try OfflineStore(path: nil)
        let open = try await store.openAccount(accountId: 4, signInMark: "mark-4")
        guard case .open(let recognised) = try await store.accountState(signInMark: "mark-4") else {
            Issue.record("the account was not recognised by its mark")
            return
        }
        #expect(recognised.openId == open.openId && recognised.accountId == 4)
        #expect(try await store.accountState(signInMark: "someone-else") == .connecting)
        #expect(try await store.accountState(signInMark: nil) == .noAccount)
    }

    @Test("closing an account makes it no longer open, and a closed record cannot be closed again by an old openId")
    func closeAccount() async throws {
        let store = try OfflineStore(path: nil)
        let open = try await store.openAccount(accountId: 4, signInMark: "m")
        #expect(try await store.closeAccount(openId: open.openId))
        #expect(try await store.openAccount() == nil)
        #expect(try await store.accountState(signInMark: "m") == .connecting)
        #expect(try await !store.closeAccount(openId: open.openId))
    }

    @Test("while connecting nothing can be edited; no account edits device items; an open account edits its own")
    func connectingAllowsNoEdits() async throws {
        #expect(AccountSyncState.connecting.editOwner == nil)
        #expect(!AccountSyncState.connecting.allowsEdits)
        #expect(AccountSyncState.noAccount.editOwner == .device)
        let account = AccountOnDevice(accountId: 6, signInMark: "m", openId: "o", openedAt: Date())
        #expect(AccountSyncState.open(account).editOwner == .account(6))
    }
}
