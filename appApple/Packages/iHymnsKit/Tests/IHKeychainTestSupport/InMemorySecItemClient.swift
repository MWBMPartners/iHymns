// InMemorySecItemClient.swift
// IHKeychainTestSupport
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: A pretend Keychain that lives only in memory, for tests. It can be
// told to fail on a chosen call, and lets a test count exactly what is in it.
//
// DETAILED: Tests must never write to the real Keychain. This copies just
// enough of the real behaviour: items are matched on their attributes, an
// add that collides on class + service + account (or class + tag + key) is a
// duplicate, and "not found" is reported like the real one.
import Foundation
import IHKeychain
import Security

public final class InMemorySecItemClient: SecItemClient, @unchecked Sendable {
    public enum Operation: String, Sendable { case add, copy, update, delete }

    public struct Item {
        public var attributes: [String: Any]
        public let persistentRef: Data
    }

    private let lock = NSRecursiveLock()
    private var stored: [Item] = []
    private var counts: [Operation: Int] = [:]
    private var failures: [Operation: [Int: OSStatus]] = [:]
    private var denied: Set<String> = []

    public func blocksCredential(_ id: String) -> Bool { lock.withLock { denied.contains(id) } }

    public func blockedAccounts(service: String) -> Set<String> {
        let prefix = service + "."
        return lock.withLock {
            Set(denied.filter { $0.hasPrefix(prefix) }.map { String($0.dropFirst(prefix.count)) })
        }
    }

    public func setCredentialBlocked(_ blocked: Bool, id: String) -> Bool {
        lock.withLock {
            if blocked { denied.insert(id) } else { denied.remove(id) }
            return denied.contains(id) == blocked
        }
    }

    private var missingReferenceAt: Int?
    private var halted = false

    /// Simulate a successful persistent insert that returned no usable reference.
    public func omitReference(onAdd number: Int) {
        lock.withLock { missingReferenceAt = (counts[.add] ?? 0) + number }
    }

    public init() {}

    // MARK: - Test controls

    /// Makes the `nth` call (1-based, counted from now) of `operation` fail.
    public func fail(_ operation: Operation, call nth: Int = 1, with status: OSStatus) {
        lock.withLock {
            failures[operation, default: [:]][(counts[operation] ?? 0) + nth] = status
        }
    }

    /// Makes every later call fail, as if the process had been killed here.
    public func halt() { lock.withLock { halted = true } }
    public func resume() { lock.withLock { halted = false } }

    public var items: [Item] { lock.withLock { stored } }
    public var callCount: Int { lock.withLock { counts.values.reduce(0, +) } }

    public func count(ofClass itemClass: CFString) -> Int {
        lock.withLock { stored.filter { $0.attributes[kSecClass as String] as? String == itemClass as String }.count }
    }

    /// A comparable picture of everything stored.
    public func snapshot() -> [String] {
        lock.withLock {
            stored.map { item in
                item.attributes.map { key, value in "\(key)=\(Self.describe(value))" }.sorted().joined(separator: ";")
            }.sorted()
        }
    }

    public func removeAll(where shouldRemove: (Item) -> Bool) {
        lock.withLock { stored.removeAll(where: shouldRemove) }
    }

    /// Plants an item directly, without counting a call.
    public func seed(_ attributes: [String: Any]) {
        lock.withLock { stored.append(Item(attributes: attributes, persistentRef: Self.newRef())) }
    }

    // MARK: - SecItemClient

    public func add(_ attributes: [String: Any]) -> (status: OSStatus, result: Any?) {
        lock.withLock {
            if let status = injected(.add) { return (status, nil) }
            var kept = attributes
            kept[kSecReturnPersistentRef as String] = nil
            if stored.contains(where: { Self.sameIdentity($0.attributes, kept) }) { return (errSecDuplicateItem, nil) }
            let item = Item(attributes: kept, persistentRef: Self.newRef())
            stored.append(item)
            if counts[.add] == missingReferenceAt { return (errSecSuccess, nil) }
            let wantsRef = attributes[kSecReturnPersistentRef as String] as? Bool == true
            return (errSecSuccess, wantsRef ? item.persistentRef : nil)
        }
    }

    public func copyMatching(_ query: [String: Any]) -> (status: OSStatus, result: Any?) {
        lock.withLock {
            if let status = injected(.copy) { return (status, nil) }
            let found = stored.filter { Self.matches($0, query) }
            guard !found.isEmpty else { return (errSecItemNotFound, nil) }
            let all = query[kSecMatchLimit as String] as? String == kSecMatchLimitAll as String
            let results: [Any] = found.map { result(for: $0, query: query) }
            return (errSecSuccess, all ? results : results[0])
        }
    }

    public func update(_ query: [String: Any], _ attributes: [String: Any]) -> OSStatus {
        lock.withLock {
            if let status = injected(.update) { return status }
            var changed = false
            for index in stored.indices where Self.matches(stored[index], query) {
                stored[index].attributes.merge(attributes) { _, new in new }
                changed = true
            }
            return changed ? errSecSuccess : errSecItemNotFound
        }
    }

    public func delete(_ query: [String: Any]) -> OSStatus {
        lock.withLock {
            if let status = injected(.delete) { return status }
            let before = stored.count
            stored.removeAll { Self.matches($0, query) }
            return stored.count < before ? errSecSuccess : errSecItemNotFound
        }
    }

    // MARK: - Matching

    private func injected(_ operation: Operation) -> OSStatus? {
        counts[operation, default: 0] += 1
        if halted { return errSecNotAvailable }
        return failures[operation]?.removeValue(forKey: counts[operation] ?? 0)
    }

    private func result(for item: Item, query: [String: Any]) -> Any {
        if query[kSecReturnAttributes as String] as? Bool == true { return item.attributes }
        if query[kSecReturnRef as String] as? Bool == true { return item.attributes[kSecValueRef as String] as Any }
        return item.attributes[kSecValueData as String] as Any
    }

    private static let controlKeys: Set<String> = [
        kSecMatchLimit as String, kSecReturnData as String, kSecReturnRef as String,
        kSecReturnAttributes as String, kSecReturnPersistentRef as String,
        kSecUseDataProtectionKeychain as String
    ]

    private static func matches(_ item: Item, _ query: [String: Any]) -> Bool {
        query.allSatisfy { key, value in
            if controlKeys.contains(key) { return true }
            if key == kSecValuePersistentRef as String { return (value as? Data) == item.persistentRef }
            return item.attributes[key].map { describe($0) == describe(value) } ?? false
        }
    }

    private static func sameIdentity(_ left: [String: Any], _ right: [String: Any]) -> Bool {
        let keys = [kSecClass, kSecAttrService, kSecAttrAccount, kSecAttrApplicationTag, kSecAttrKeyClass].map { $0 as String }
        guard keys.allSatisfy({ describe(left[$0] as Any) == describe(right[$0] as Any) }) else { return false }
        // Two different keys may share a tag; only the same key is a duplicate.
        return describe(left[kSecValueRef as String] as Any) == describe(right[kSecValueRef as String] as Any)
            || left[kSecClass as String] as? String != kSecClassKey as String
    }

    private static func describe(_ value: Any) -> String {
        if let data = value as? Data { return data.base64EncodedString() }
        return String(describing: value)
    }

    private static func newRef() -> Data { Data(UUID().uuidString.utf8) }
}
