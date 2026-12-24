// ExecutionTests.swift
// RecoveryCoreTests
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// Tests the execution checks with invented files and inventories. No Security
// framework, real files or Keychain access is needed.
import Foundation
import Testing
@testable import RecoveryCore

@Suite("Recovery execution")
struct ExecutionTests {
    private let now = Date(timeIntervalSince1970: 1_800_000_000)
    private let identity = KeychainIdentity(
        path: "/disposable.keychain-db", volume: "00000000-0000-0000-0000-000000000001", device: 1, inode: 2,
        birthSeconds: 100, birthNanoseconds: 0
    )

    @Test("a plan older than one hour or dated in the future is rejected")
    func expiry() throws {
        for age in [-1.0, 3_600, 7_200] {
            let saved = try SavedPlan(created: now.addingTimeInterval(-age), keychain: identity, inventory: Inventory())
            #expect(throws: ExecutionError.invalidTime) { try saved.validateTimeAndFormat(now: now) }
        }
    }

    @Test("old plan versions and malformed or edited plan contents are rejected")
    func malformedPlans() throws {
        let inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let encoded = try JSONEncoder().encode(saved)
        var document = try #require(JSONSerialization.jsonObject(with: encoded) as? [String: Any])
        document["version"] = 1
        let old = try JSONDecoder().decode(SavedPlan.self, from: JSONSerialization.data(withJSONObject: document))
        #expect(throws: ExecutionError.invalidPlan) { try old.validateTimeAndFormat(now: now) }
        document["version"] = 2
        document["inventoryDigest"] = "a broken base64 field"
        #expect(throws: DecodingError.self) {
            try JSONDecoder().decode(SavedPlan.self, from: JSONSerialization.data(withJSONObject: document))
        }
        document["inventoryDigest"] = saved.inventoryDigest.base64EncodedString()
        var plan = try #require(document["plan"] as? [String: Any])
        plan["deletions"] = [Any]()
        document["plan"] = plan
        let edited = try JSONDecoder().decode(SavedPlan.self, from: JSONSerialization.data(withJSONObject: document))
        #expect(throws: ExecutionError.changedInventory) {
            try edited.validate(identity: identity, inventory: inventory, now: now)
        }
    }

    @Test("post-confirmation recheck rejects a file substituted at the same pathname")
    func substitutedFile() throws {
        let inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        let replacement = KeychainIdentity(path: identity.path, volume: identity.volume, device: identity.device,
                                           inode: identity.inode + 1, birthSeconds: identity.birthSeconds, birthNanoseconds: 0)
        #expect(throws: ExecutionError.changedKeychain) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now }, snapshot: { (replacement, inventory) },
                                  delete: { _, _ in Issue.record("Must not delete from the substituted file") })
        }
    }

    @Test("post-confirmation recheck rejects a changed inventory even if the deletion set is identical")
    func changedInventory() throws {
        let inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        var changed = inventory
        changed.passwords[0].modified = now.addingTimeInterval(1)
        #expect(Planner.plan(changed).deletions == saved.plan.deletions)
        #expect(throws: ExecutionError.changedInventory) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now }, snapshot: { (identity, changed) },
                                  delete: { _, _ in Issue.record("Must not delete from a changed inventory") })
        }
    }

    @Test("an expired or incorrectly confirmed plan cannot delete anything")
    func expiredOrIncorrectConfirmation() throws {
        let inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        let incorrectPhrases: [String?] = [nil, "DELETE 1", saved.confirmationPhrase(for: bytes) + " "]
        for phrase in incorrectPhrases {
            #expect(throws: ExecutionError.incorrectConfirmation) {
                try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: phrase,
                                      now: { now }, snapshot: { (identity, inventory) },
                                      delete: { _, _ in Issue.record("Must not delete without exact confirmation") })
            }
        }
        #expect(throws: ExecutionError.invalidTime) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now.addingTimeInterval(3600) }, snapshot: { (identity, inventory) },
                                  delete: { _, _ in Issue.record("Must not delete after the review window expires") })
        }
    }

    @Test("a successful request that leaves its target present aborts and cannot delete later targets")
    func absenceRequired() throws {
        let inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        var attempts = [Data]()
        #expect(throws: ExecutionError.stopped(verified: 0, targetMayHaveChanged: true,
                                                reason: ExecutionError.changedInventory.description)) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now }, snapshot: { (identity, inventory) },
                                  delete: { target, _ in attempts.append(target.ref) })
        }
        #expect(attempts == [Data("c".utf8)])
    }

    @Test("a failure after one verified deletion stops the batch and invalidates the old plan")
    func partialFailure() throws {
        var inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        var attempts = [Data]()
        #expect(throws: ExecutionError.stopped(verified: 1, targetMayHaveChanged: true,
                                                reason: ExecutionError.uncertainInventory.description)) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now }, snapshot: { (identity, inventory) },
                                  delete: { target, expected in
                #expect(expected == inventory.ordered)
                attempts.append(target.ref)
                if target.ref == Data("k".utf8) { throw ExecutionError.uncertainInventory }
                inventory = inventory.removing(target)
            })
        }
        #expect(attempts == [Data("c".utf8), Data("k".utf8)])
        #expect(inventory.keys.count == 1 && inventory.passwords.count == 1)
        #expect(throws: ExecutionError.changedInventory) {
            try saved.validate(identity: identity, inventory: inventory, now: now)
        }
    }

    @Test("changes to unrelated rows during a batch stop further deletions")
    func unrelatedChangesMidRun() throws {
        var inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        #expect(throws: ExecutionError.stopped(verified: 0, targetMayHaveChanged: true,
                                                reason: ExecutionError.changedInventory.description)) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now }, snapshot: { (identity, inventory) },
                                  delete: { target, _ in
                inventory = inventory.removing(target)
                inventory.passwords.append(PasswordItem(ref: Data([3]), service: "com.example.other",
                                                        account: "example", certificateDER: nil))
            })
        }
        #expect(inventory.passwords.map(\.ref) == [Data("r".utf8), Data([3])])
    }

    @Test("an unchanged inventory can be returned in any order and each deletion is verified")
    func completedRun() throws {
        var inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        inventory.passwords.reverse()
        let verified = try PlanExecution.run(
            saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
            now: { now }, snapshot: { (identity, inventory) }, delete: { target, _ in inventory = inventory.removing(target) }
        )
        #expect(verified == 3)
        #expect(inventory.passwords.isEmpty)
    }

    @Test("a protected identity change between confirmation and a delete stops that delete")
    func preDeleteChange() throws {
        var inventory = temporaryIdentity()
        let saved = try SavedPlan(created: now, keychain: identity, inventory: inventory)
        let bytes = try JSONEncoder().encode(saved)
        var reads = 0
        #expect(throws: ExecutionError.stopped(verified: 0, targetMayHaveChanged: false,
                                                reason: ExecutionError.changedInventory.description)) {
            try PlanExecution.run(saved: saved, planBytes: bytes, confirmation: saved.confirmationPhrase(for: bytes),
                                  now: { now }, snapshot: {
                reads += 1
                if reads == 2 { inventory.passwords[0].account = Planner.persistentLabel }
                return (identity, inventory)
            }, delete: { _, _ in Issue.record("Protected key must not be deleted") })
        }
    }
}
