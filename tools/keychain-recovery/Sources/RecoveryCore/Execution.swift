// Execution.swift
// RecoveryCore
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// Binds a reviewed plan to a file and an inventory. The execution checks can
// be tested with in-memory snapshots and a pretend delete operation.
import CryptoKit
import Foundation

/// File identity observed by the macOS adapter.
public struct KeychainIdentity: Sendable, Codable, Equatable {
    public let path: String
    public let volume: String
    public let device: Int32
    public let inode: UInt64
    public let birthSeconds: Int64
    public let birthNanoseconds: Int64

    public init(path: String, volume: String, device: Int32, inode: UInt64, birthSeconds: Int64, birthNanoseconds: Int64) {
        self.path = path
        self.volume = volume
        self.device = device
        self.inode = inode
        self.birthSeconds = birthSeconds
        self.birthNanoseconds = birthNanoseconds
    }
}

/// The inventory stays in memory. Only its digest and the exact deletion list are saved.
public struct SavedPlan: Sendable, Codable {
    public let version: Int
    public let created: Date
    public let keychain: KeychainIdentity
    public let inventoryDigest: Data
    public let plan: Plan

    public init(created: Date, keychain: KeychainIdentity, inventory: Inventory) throws {
        version = 2
        self.created = created
        self.keychain = keychain
        inventoryDigest = try Self.digest(inventory)
        plan = Planner.plan(inventory)
    }

    /// Encodes all observed rows in a fixed order, including protected and unrelated rows.
    private static func digest(_ inventory: Inventory) throws -> Data {
        let encoder = JSONEncoder()
        encoder.outputFormatting = .sortedKeys
        return Data(SHA256.hash(data: try encoder.encode(inventory.ordered)))
    }

    /// Rejects structurally invalid or stale plans before touching the target file.
    public func validateTimeAndFormat(now: Date) throws {
        guard version == 2, keychain.path.hasPrefix("/"), !keychain.path.utf8.contains(0),
              UUID(uuidString: keychain.volume) != nil, keychain.inode != 0, keychain.birthSeconds > 0,
              (0..<1_000_000_000).contains(keychain.birthNanoseconds), inventoryDigest.count == 32,
              plan.deletions.allSatisfy({ !$0.ref.isEmpty }),
              Set(plan.deletions.map(\.ref)).count == plan.deletions.count else { throw ExecutionError.invalidPlan }
        let age = now.timeIntervalSince(created)
        guard age.isFinite, (0..<3600).contains(age) else { throw ExecutionError.invalidTime }
    }

    /// Requires the same file, observed inventory and deletion set the operator reviewed.
    public func validate(identity: KeychainIdentity, inventory: Inventory, now: Date) throws {
        try validateTimeAndFormat(now: now)
        guard identity == keychain else { throw ExecutionError.changedKeychain }
        let fresh = Planner.plan(inventory)
        guard !fresh.blocked else { throw ExecutionError.uncertainInventory }
        guard try Self.digest(inventory) == inventoryDigest, fresh == plan else {
            throw ExecutionError.changedInventory
        }
    }

    /// Requires the exact phrase for the complete saved document.
    public func confirmationPhrase(for planBytes: Data) -> String {
        "DELETE \(plan.deletions.count) \(Self.identifier(planBytes, length: 12))"
    }

    /// Identifies the displayed item locally without showing its persistent reference.
    public static func identifier(_ bytes: Data, length: Int = 32) -> String {
        SHA256.hash(data: bytes).prefix(length).map { String(format: "%02x", $0) }.joined()
    }
}

public enum ExecutionError: Error, CustomStringConvertible, Equatable {
    case invalidPlan, invalidTime, incorrectConfirmation, changedKeychain, changedInventory, uncertainInventory
    case stopped(verified: Int, targetMayHaveChanged: Bool, reason: String)

    public var description: String {
        switch self {
        case .invalidPlan: "Invalid or unsupported plan. Make a new plan and review it."
        case .invalidTime: "The plan has expired or has a future date. Make a new plan and review it."
        case .incorrectConfirmation: "Confirmation did not match. Nothing was deleted."
        case .changedKeychain: "The Keychain file changed. Make a new plan and review it."
        case .changedInventory: "The inventory or reviewed deletion list changed. Make a new plan and review it."
        case .uncertainInventory: "The inventory is incomplete or inconsistent. Nothing further can be deleted safely."
        case let .stopped(verified, targetMayHaveChanged, reason):
            "Stopped after \(verified) verified deletion(s). "
            + (targetMayHaveChanged ? "The last attempt may have changed its target. " : "")
            + "\(reason) Start with a new read-only inventory before taking further action."
        }
    }
}

/// Runs only after confirmation. Rechecks the full inventory between deletions.
public enum PlanExecution {
    public static func run(
        saved: SavedPlan, planBytes: Data, confirmation: String?,
        now: () -> Date,
        snapshot: () throws -> (identity: KeychainIdentity, inventory: Inventory),
        delete: (Deletion, Inventory) throws -> Void
    ) throws -> Int {
        guard confirmation == saved.confirmationPhrase(for: planBytes) else {
            throw ExecutionError.incorrectConfirmation
        }
        let initial = try snapshot()
        try saved.validate(identity: initial.identity, inventory: initial.inventory, now: now())
        var expected = initial.inventory.ordered
        var verified = 0
        for target in saved.plan.deletions {
            var attempted = false
            do {
                let before = try snapshot()
                guard before.identity == saved.keychain else { throw ExecutionError.changedKeychain }
                guard before.inventory.ordered == expected else { throw ExecutionError.changedInventory }
                try saved.validateTimeAndFormat(now: now())
                // The adapter checks the exact target and file again before issuing the delete.
                attempted = true
                try delete(target, expected)
                let after = try snapshot()
                guard after.identity == saved.keychain else { throw ExecutionError.changedKeychain }
                expected = expected.removing(target)
                guard after.inventory.ordered == expected else { throw ExecutionError.changedInventory }
                verified += 1
            } catch {
                throw ExecutionError.stopped(verified: verified, targetMayHaveChanged: attempted, reason: "\(error)")
            }
        }
        return verified
    }
}
