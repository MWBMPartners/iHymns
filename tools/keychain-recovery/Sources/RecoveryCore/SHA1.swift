// SHA1.swift
// RecoveryCore
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// The Keychain identifies a public key by the SHA-1 of its bytes. SHA-1 is
// used only for that matching, never for security.
import CryptoKit
import Foundation

public enum SHA1 {
    public static func hash(_ data: Data) -> Data {
        Data(Insecure.SHA1.hash(data: data))
    }

    public static func hex(_ data: Data) -> String {
        hash(data).map { String(format: "%02x", $0) }.joined()
    }
}
