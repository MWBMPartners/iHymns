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
    func setCredentialBlocked(_ blocked: Bool, id: String)
    func add(_ attributes: [String: Any]) -> (status: OSStatus, result: Any?)
    func copyMatching(_ query: [String: Any]) -> (status: OSStatus, result: Any?)
    func update(_ query: [String: Any], _ attributes: [String: Any]) -> OSStatus
    func delete(_ query: [String: Any]) -> OSStatus
}

/// The real Keychain. Refuses every call inside a test host.
public struct SystemSecItemClient: SecItemClient {
    public init() {}

    // Separate per-entry flags avoid read/modify/write races on a shared list.
    // They only deny use. A missing flag never grants trust without the credential.
    public func blocksCredential(_ id: String) -> Bool {
        if KeychainHostGuard.isRefused { return true }
        return UserDefaults.standard.object(forKey: "ihymns.removal." + id) != nil
    }

    public func setCredentialBlocked(_ blocked: Bool, id: String) {
        if KeychainHostGuard.isRefused { return }
        let key = "ihymns.removal." + id
        if blocked {
            UserDefaults.standard.set(true, forKey: key)
        } else {
            UserDefaults.standard.removeObject(forKey: key)
        }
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
