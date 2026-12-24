// main.swift
// ihymns-keychain-recovery
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// Shows an exact deletion plan without writing to the Keychain. A separate
// invocation checks the saved plan and requires interactive confirmation.
import Darwin
import Foundation
import RecoveryCore
import Security

private let maximumPlanSize = 32 * 1024 * 1024

func fail(_ message: String) -> Never {
    FileHandle.standardError.write(Data((message + "\n").utf8))
    exit(1)
}

/// Accept only the documented options, each at most once.
func options(_ arguments: [String]) -> [String: String] {
    let values: Set<String> = ["--keychain", "--save-plan", "--plan"]
    let flags: Set<String> = ["--execute", "--i-have-a-keychain-backup"]
    var result: [String: String] = [:]
    var remaining = arguments[...]
    while let option = remaining.popFirst() {
        guard result[option] == nil else { fail("Option repeated: \(option)") }
        if values.contains(option) {
            guard let value = remaining.popFirst(), !value.isEmpty, !value.hasPrefix("--") else {
                fail("Missing value for \(option).")
            }
            result[option] = value
        } else if flags.contains(option) {
            result[option] = ""
        } else {
            fail("Unknown option. Use --help for usage.")
        }
    }
    return result
}

/// Show every proposed target in execution order. IDs are hashes of the references.
func report(_ plan: Plan) {
    print("Proposed deletions (\(plan.deletions.count)):")
    for item in plan.deletions {
        print("  \(item.kind.rawValue) \(item.name) [\(SavedPlan.identifier(item.ref))]")
    }
    print("Long-lived identity: \(plan.persistentIdentity.rawValue)")
    if plan.blocked {
        print("Deletion blocked because ownership or inventory could not be established.")
    } else {
        print("Protected iHymns items: \(plan.protectedCount)")
        print("Unrelated items (not listed): \(plan.unrelatedCount)")
        print("Items without proven ownership: \(plan.unproven.count)")
    }
    for line in Set(plan.unproven).sorted() { print("  \(line)") }
    print("Rows that could not be read: \(plan.unreadableCount)")
}

/// Save precise item references in a new file readable only by its owner.
func savePlan(_ saved: SavedPlan, at path: String) throws {
    let encoder = JSONEncoder()
    encoder.outputFormatting = [.prettyPrinted, .sortedKeys]
    let bytes = try encoder.encode(saved)
    guard bytes.count <= maximumPlanSize else { throw ExecutionError.invalidPlan }
    let descriptor = Darwin.open(path, O_WRONLY | O_CREAT | O_EXCL | O_NOFOLLOW | O_CLOEXEC, mode_t(0o600))
    guard descriptor >= 0 else { fail("Could not create a new private plan file.") }
    let handle = FileHandle(fileDescriptor: descriptor, closeOnDealloc: true)
    try handle.write(contentsOf: bytes)
    try handle.synchronize()
    try handle.close()
}

/// Do not read from symlinks, pipes or unexpectedly large plan files.
func readPlan(at path: String) throws -> Data {
    let descriptor = Darwin.open(path, O_RDONLY | O_NOFOLLOW | O_CLOEXEC | O_NONBLOCK)
    guard descriptor >= 0 else { throw ExecutionError.invalidPlan }
    let handle = FileHandle(fileDescriptor: descriptor, closeOnDealloc: true)
    var file = stat()
    guard fstat(descriptor, &file) == 0, (file.st_mode & mode_t(S_IFMT)) == mode_t(S_IFREG),
          file.st_size > 0, file.st_size <= Int64(maximumPlanSize),
          let data = try handle.read(upToCount: maximumPlanSize + 1),
          Int64(data.count) == file.st_size else { throw ExecutionError.invalidPlan }
    return data
}

/// Prompt only after the reviewed plan matches the current inventory.
func execute(path: String) throws {
    guard isatty(STDIN_FILENO) == 1, isatty(STDOUT_FILENO) == 1 else {
        fail("Execution needs a terminal for the report and typed confirmation.")
    }
    let bytes = try readPlan(at: path)
    let saved = try JSONDecoder().decode(SavedPlan.self, from: bytes)
    try saved.validateTimeAndFormat(now: Date())
    let keychain = try Keychain(path: saved.keychain.path)
    guard keychain.identity == saved.keychain else { throw ExecutionError.changedKeychain }
    let initial = try keychain.snapshot()
    try saved.validate(identity: initial.identity, inventory: initial.inventory, now: Date())

    print("Keychain: \(saved.keychain.path.debugDescription)")
    report(saved.plan)
    guard !saved.plan.deletions.isEmpty else { return }
    print("The backup flag records your statement. This tool cannot verify that the backup can be restored.")
    print("Type exactly \"\(saved.confirmationPhrase(for: bytes))\" to authorize these deletions:")
    let confirmation = readLine(strippingNewline: true)
    let verified = try PlanExecution.run(
        saved: saved, planBytes: bytes, confirmation: confirmation, now: { Date() },
        snapshot: keychain.snapshot, delete: { try keychain.delete($0, expected: $1) }
    )
    print("Verified deletion of \(verified) item(s).")
}

let arguments = Array(CommandLine.arguments.dropFirst())
if arguments == ["--help"] {
    print("""
    ihymns-keychain-recovery --keychain PATH [--save-plan FILE]          (read only)
    ihymns-keychain-recovery --execute --plan FILE --i-have-a-keychain-backup
    """)
    exit(0)
}

let parsed = options(arguments)
let executing = parsed["--execute"] != nil
// This build has no independent proof of a restorable backup. Only a
// separately built disposable-VM integration binary may exercise deletion.
#if !IHYMNS_DISPOSABLE_RECOVERY_TEST
if executing { fail("Read-only build. A backup assertion cannot prove recovery is possible.") }
#endif
if executing {
    guard parsed.count == 3, parsed["--plan"] != nil, parsed["--i-have-a-keychain-backup"] != nil else {
        fail("Execution requires exactly --execute --plan FILE --i-have-a-keychain-backup.")
    }
} else if parsed["--plan"] != nil || parsed["--i-have-a-keychain-backup"] != nil {
    fail("The plan and backup options require --execute.")
}

// No Keychain API may prompt or unlock a locked Keychain during the run.
let interaction = SecKeychainSetUserInteractionAllowed(false)
guard interaction == errSecSuccess else { fail("Could not disable Keychain prompts.") }

do {
    if executing, let path = parsed["--plan"] {
        try execute(path: path)
    } else {
        guard let path = parsed["--keychain"] else { fail("Specify an explicit file Keychain.") }
        let snapshot = try Keychain(path: path).snapshot()
        let saved = try SavedPlan(created: Date(), keychain: snapshot.identity, inventory: snapshot.inventory)
        print("Read only. Keychain: \(snapshot.identity.path.debugDescription)")
        report(saved.plan)
        if let path = parsed["--save-plan"], !saved.plan.blocked {
            try savePlan(saved, at: path)
            print("Private plan saved to \(path.debugDescription). Review it before using --execute.")
        } else if parsed["--save-plan"] != nil {
            fail("No plan was saved because the inventory did not establish safe ownership.")
        }
    }
} catch {
    fail("\(error)")
}
