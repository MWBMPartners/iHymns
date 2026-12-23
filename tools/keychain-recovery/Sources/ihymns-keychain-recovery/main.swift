// main.swift
// ihymns-keychain-recovery
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Shows which leftover iHymns test items are in your keychain. It
// deletes nothing unless you ask, show it the reviewed plan, and type the
// confirmation it prints. See ../../README.md.
import CryptoKit
import Foundation
import RecoveryCore
import Security

struct SavedPlan: Codable {
    var created: Date
    var keychain: String
    var plan: Plan
}

func fail(_ message: String) -> Never {
    FileHandle.standardError.write(Data((message + "\n").utf8))
    exit(1)
}

func option(_ name: String, in arguments: [String]) -> String? {
    guard let index = arguments.firstIndex(of: name), index + 1 < arguments.count else { return nil }
    return arguments[index + 1]
}

func report(_ plan: Plan) {
    let counts = Dictionary(grouping: plan.deletions, by: \.kind).mapValues(\.count)
    print("Would delete \(plan.deletions.count) item(s):")
    for (kind, count) in counts.sorted(by: { $0.key.rawValue < $1.key.rawValue }) { print("  \(kind.rawValue): \(count)") }
    print("Long-lived identity: \(plan.persistentIdentity.rawValue) (never deleted)")
    print("Protected iHymns items: \(plan.protectedCount)")
    print("Unproven, left alone: \(plan.unproven.count)")
    for line in Set(plan.unproven).sorted() { print("  \(line)") }
    print("Unrelated items (not listed): \(plan.unrelatedCount)")
    print("Could not be read (not examined): \(plan.unreadableCount)")
}

let arguments = Array(CommandLine.arguments.dropFirst())
let known: Set<String> = ["--keychain", "--save-plan", "--execute", "--plan", "--i-have-a-keychain-backup", "--help"]
for argument in arguments where argument.hasPrefix("--") && !known.contains(argument) { fail("unknown option: \(argument)") }
if arguments.contains("--help") {
    print("""
    ihymns-keychain-recovery [--keychain PATH] [--save-plan FILE]          (read only)
    ihymns-keychain-recovery --execute --plan FILE --i-have-a-keychain-backup
    """)
    exit(0)
}

// A dry run must never pop up password prompts.
if !arguments.contains("--execute") { _ = SecKeychainSetUserInteractionAllowed(false) }

do {
    if arguments.contains("--execute") {
        guard let path = option("--plan", in: arguments) else { fail("--execute needs --plan FILE") }
        guard arguments.contains("--i-have-a-keychain-backup") else {
            fail("Back up the keychain first, then pass --i-have-a-keychain-backup. Deleting a key cannot be undone.")
        }
        let bytes = try Data(contentsOf: URL(fileURLWithPath: path))
        let saved = try JSONDecoder().decode(SavedPlan.self, from: bytes)
        guard Date().timeIntervalSince(saved.created) < 3600 else { fail("That plan is over an hour old. Make a new one and review it.") }
        let keychain = try Keychain(path: saved.keychain)
        // Look again now, and only delete what is still proven AND was reviewed.
        let fresh = Planner.plan(try keychain.inventory())
        let deletions = saved.plan.deletions.filter { fresh.deletions.contains($0) }
        report(fresh)
        let digest = SHA256.hash(data: bytes).prefix(4).map { String(format: "%02x", $0) }.joined()
        let phrase = "DELETE \(deletions.count) \(digest)"
        print("\nType exactly \"\(phrase)\" to delete these items:")
        guard readLine() == phrase else { fail("Not confirmed. Nothing was deleted.") }
        var done = 0
        do {
            for deletion in deletions {
                try keychain.delete(deletion)
                done += 1
            }
        } catch {
            fail("Stopped after deleting \(done) of \(deletions.count): \(error)")
        }
        print("Deleted \(done) item(s).")
    } else {
        let path = option("--keychain", in: arguments)
            ?? NSHomeDirectory() + "/Library/Keychains/login.keychain-db"
        let plan = Planner.plan(try Keychain(path: path).inventory())
        print("Read only. Keychain: \(path)\n")
        report(plan)
        if let out = option("--save-plan", in: arguments) {
            let saved = SavedPlan(created: Date(), keychain: path, plan: plan)
            try JSONEncoder().encode(saved).write(to: URL(fileURLWithPath: out), options: .withoutOverwriting)
            print("\nPlan saved to \(out). Review it before using --execute.")
        }
    }
} catch {
    fail("\(error)")
}
