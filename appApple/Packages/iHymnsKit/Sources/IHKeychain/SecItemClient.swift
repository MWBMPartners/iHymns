// SecItemClient.swift
// IHKeychain
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: The one doorway to Apple's Keychain. Everything that wants to save,
// read or delete a Keychain item goes through here, so tests can swap in a
// pretend Keychain and the real one can refuse to open during a test run.
//
// DETAILED: `SystemSecItemClient` is the ONLY type allowed to call the
// `SecItem*` functions (guard: `tests/test-apple-keychain-isolation.js`).
// Inside a test host it does nothing and returns `errSecNotAvailable`,
// never `errSecItemNotFound`: callers read "not found" as "create one", so
// that answer would turn a refusal into new items.
// https://developer.apple.com/documentation/security/keychain_services
import Foundation
import Security

/// The four Keychain operations the app uses.
public protocol SecItemClient: Sendable {
    /// A denial contains no token. It must survive a failed Keychain write.
    func blocksCredential(_ id: String) -> Bool
    func blockedAccounts(service: String) -> Set<String>
    func setCredentialBlocked(_ blocked: Bool, id: String) -> Bool
    func add(_ attributes: [String: Any]) -> (status: OSStatus, result: Any?)
    func copyMatching(_ query: [String: Any]) -> (status: OSStatus, result: Any?)
    func update(_ query: [String: Any], _ attributes: [String: Any]) -> OSStatus
    func delete(_ query: [String: Any]) -> OSStatus
}

/// The real Keychain. Refuses every call inside a test host.
public struct SystemSecItemClient: SecItemClient {
    public init() {}

    // Keep only denial flags for hashed identifiers, separate from Keychain
    // availability. The exact app domain avoids command-line defaults.
    private static let prefix = "ihymns.removal."

    public func blocksCredential(_ id: String) -> Bool {
        if KeychainHostGuard.isRefused { return true }
        return CFPreferencesCopyValue((Self.prefix + id) as CFString, kCFPreferencesCurrentApplication,
                                      kCFPreferencesCurrentUser, kCFPreferencesAnyHost) != nil
    }

    /// A failed absence check can leave a retry flag with no Keychain row.
    public func blockedAccounts(service: String) -> Set<String> {
        if KeychainHostGuard.isRefused { return [] }
        let prefix = Self.prefix + service + "."
        let keys = CFPreferencesCopyKeyList(kCFPreferencesCurrentApplication, kCFPreferencesCurrentUser,
                                            kCFPreferencesAnyHost) as? [String] ?? []
        return Set(keys.filter { $0.hasPrefix(prefix) }.map { String($0.dropFirst(prefix.count)) })
    }

    /// Require a successful write to the preferences store and read-back.
    /// A false return means persistence could not be established.
    public func setCredentialBlocked(_ blocked: Bool, id: String) -> Bool {
        if KeychainHostGuard.isRefused { return false }
        CFPreferencesSetValue((Self.prefix + id) as CFString, blocked ? kCFBooleanTrue : nil,
                              kCFPreferencesCurrentApplication, kCFPreferencesCurrentUser, kCFPreferencesAnyHost)
        return CFPreferencesSynchronize(kCFPreferencesCurrentApplication, kCFPreferencesCurrentUser,
                                        kCFPreferencesAnyHost) && blocksCredential(id) == blocked
    }

    public func add(_ attributes: [String: Any]) -> (status: OSStatus, result: Any?) {
        guard !KeychainHostGuard.isRefused else { return (errSecNotAvailable, nil) }
        var result: CFTypeRef?
        let status = SecItemAdd(attributes as CFDictionary, &result)
        return (status, result)
    }

    public func copyMatching(_ query: [String: Any]) -> (status: OSStatus, result: Any?) {
        guard !KeychainHostGuard.isRefused else { return (errSecNotAvailable, nil) }
        var result: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &result)
        return (status, result)
    }

    public func update(_ query: [String: Any], _ attributes: [String: Any]) -> OSStatus {
        guard !KeychainHostGuard.isRefused else { return errSecNotAvailable }
        return SecItemUpdate(query as CFDictionary, attributes as CFDictionary)
    }

    public func delete(_ query: [String: Any]) -> OSStatus {
        guard !KeychainHostGuard.isRefused else { return errSecNotAvailable }
        return SecItemDelete(query as CFDictionary)
    }
}
