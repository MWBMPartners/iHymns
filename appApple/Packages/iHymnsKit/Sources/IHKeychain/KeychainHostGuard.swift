// KeychainHostGuard.swift
// IHKeychain
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: "Am I running inside a test or a preview? Then keep your hands off
// the real Keychain."
//
// DETAILED: Tests once created certificates and keys in the developer's own
// Keychain, and they piled up without limit. Injected pretend Keychains are
// the first defence; this is the second, for a test that forgets to inject
// one. There is deliberately NO flag or environment variable that switches
// it off.
import Foundation
import MachO

/// Decides whether this process may touch the real Keychain.
public enum KeychainHostGuard {
    /// Recheck on each call because a host can load a test bundle after startup.
    public static var isRefused: Bool { isTestHost(HostFacts.current()) }

    /// The facts the decision rests on, separated so tests can feed any mix.
    public struct HostFacts: Sendable {
        public var hasXCTestClass: Bool
        public var processName: String
        public var environment: [String: String]
        public var loadedImagePaths: [String]

        public init(hasXCTestClass: Bool, processName: String, environment: [String: String], loadedImagePaths: [String]) {
            self.hasXCTestClass = hasXCTestClass
            self.processName = processName
            self.environment = environment
            self.loadedImagePaths = loadedImagePaths
        }

        static func current() -> HostFacts {
            var paths: [String] = []
            for index in 0..<_dyld_image_count() {
                if let name = _dyld_get_image_name(index) { paths.append(String(cString: name)) }
            }
            return HostFacts(
                hasXCTestClass: NSClassFromString("XCTestCase") != nil,
                processName: ProcessInfo.processInfo.processName,
                environment: ProcessInfo.processInfo.environment,
                loadedImagePaths: paths
            )
        }
    }

    /// Pure decision: any one sign of a test or preview host is enough.
    public static func isTestHost(_ facts: HostFacts) -> Bool {
        if facts.hasXCTestClass { return true }
        if ["swiftpm-testing-helper", "xctest"].contains(facts.processName) { return true }
        if facts.environment["IHYMNS_DENY_KEYCHAIN"] != nil { return true }
        if facts.environment["XCTestBundlePath"] != nil { return true }
        if facts.environment["XCTestSessionIdentifier"] != nil { return true }
        if facts.environment["XCTestConfigurationFilePath"] != nil { return true }
        if facts.environment["XCODE_RUNNING_FOR_PREVIEWS"] != nil { return true }
        return facts.loadedImagePaths.contains { path in
            path.contains(".xctest/") || path.contains("/Testing.framework/") || path.hasSuffix("/libTesting.dylib")
        }
    }
}
