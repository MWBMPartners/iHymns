// OfflineStore+AccountOnDevice.swift
// IHPersistence
//
// ELI5: The one record of which account is open on this device right now, and the three states the app can
// be in: no account, connecting, or open.
//
// DETAILED: #2300 plan section 2.2 and 2.3. `account_on_device` holds the account number, a fingerprint of the
// sign-in (never the sign-in itself), a fresh `openId` for each opening, and `closedAt`. A unique index lets at
// most one row have an empty `closedAt`. A closed row is kept so its items can be held for 30 days (step S8, `OfflineStore+AccountHold.swift`).
import Foundation
import GRDB

/// The account that is open on this device.
public struct AccountOnDevice: Sendable, Equatable {
    public let accountId: Int
    /// A fingerprint of the sign-in token, never the token.
    public let signInMark: String
    /// A new random id each time the account is opened here. An answer is applied only while this is still the open one.
    public let openId: String
    public let openedAt: Date

    public var owner: SavedOwner { .account(accountId) }
}

/// The only three states (plan section 2.3).
public enum AccountSyncState: Sendable, Equatable {
    /// Signed out.
    case noAccount
    /// Signed in, but the account number is not known yet. Nothing can be edited or sent.
    case connecting
    /// The account number is known.
    case open(AccountOnDevice)

    /// Whose items an edit goes to, or nil while nothing can be edited.
    public var editOwner: SavedOwner? {
        switch self {
        case .noAccount: return .device
        case .connecting: return nil
        case .open(let account): return account.owner
        }
    }

    public var allowsEdits: Bool { editOwner != nil }
}

struct AccountOnDeviceRecord: Codable, FetchableRecord, PersistableRecord, Sendable, Equatable {
    static let databaseTableName = "account_on_device"

    var openId: String
    var accountId: Int
    var signInMark: String
    var openedAt: Date
    var closedAt: Date?

    func toAccount() -> AccountOnDevice {
        AccountOnDevice(accountId: accountId, signInMark: signInMark, openId: openId, openedAt: openedAt)
    }
}

extension OfflineStore {
    static func createAccountOnDeviceTable(_ database: Database) throws {
        try database.create(table: "account_on_device") { table in
            table.primaryKey("openId", .text)
            table.column("accountId", .integer).notNull()
            table.column("signInMark", .text).notNull()
            table.column("openedAt", .datetime).notNull()
            table.column("closedAt", .datetime)
        }
        // At most one row has an empty `closedAt`: every such row has the same value (1), so a second one is refused.
        try database.execute(sql: "CREATE UNIQUE INDEX account_on_device_one_open ON account_on_device ((1)) WHERE closedAt IS NULL")
    }

    /// Opens `accountId` with the given sign-in mark. Any other open account is closed in the same transaction.
    /// Opening the account that is already open with the same mark changes nothing and returns the same `openId`.
    @discardableResult
    public func openAccount(accountId: Int, signInMark: String, now: Date = Date()) async throws -> AccountOnDevice {
        try await dbQueue.write { database in
            let open = try AccountOnDeviceRecord.filter(Column("closedAt") == nil).fetchOne(database)
            if let open, open.accountId == accountId, open.signInMark == signInMark { return open.toAccount() }
            try database.execute(sql: "UPDATE account_on_device SET closedAt = ? WHERE closedAt IS NULL", arguments: [now])
            // Someone else's confirmed items leave the device; their unsent ones are held, out of sight (step S8).
            try Self.holdOtherAccounts(database, except: accountId, now: now)
            // This account is open again, so any earlier hold on it has ended: its rows are its own again.
            try database.execute(sql: "DELETE FROM account_on_device WHERE accountId = ? AND closedAt IS NOT NULL", arguments: [accountId])
            let record = AccountOnDeviceRecord(
                openId: UUID().uuidString, accountId: accountId, signInMark: signInMark, openedAt: now, closedAt: nil
            )
            try record.insert(database)
            return record.toAccount()
        }
    }

    /// Closes the open account if it is still the one named by `openId`. Returns whether it closed anything.
    @discardableResult
    public func closeAccount(openId: String, now: Date = Date()) async throws -> Bool {
        try await dbQueue.write { database in
            try database.execute(
                sql: "UPDATE account_on_device SET closedAt = ? WHERE openId = ? AND closedAt IS NULL", arguments: [now, openId]
            )
            return database.changesCount > 0
        }
    }

    /// The account that is open now, if any.
    public func openAccount() async throws -> AccountOnDevice? {
        try await dbQueue.read { database in
            try AccountOnDeviceRecord.filter(Column("closedAt") == nil).fetchOne(database)?.toAccount()
        }
    }

    /// Which of the three states applies. `signInMark` is the fingerprint of the sign-in on this device, or nil when
    /// signed out. An open account is recognised only when its recorded mark is the same, so an offline launch opens
    /// the right account and anything else is "connecting".
    public func accountState(signInMark: String?) async throws -> AccountSyncState {
        guard let signInMark else { return .noAccount }
        if let open = try await openAccount(), open.signInMark == signInMark { return .open(open) }
        return .connecting
    }
}
