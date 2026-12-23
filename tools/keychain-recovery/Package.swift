// swift-tools-version: 6.2
// Package.swift
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// A separate package on purpose: the app never links this.
import PackageDescription

let package = Package(
    name: "keychain-recovery",
    platforms: [.macOS(.v26)],
    targets: [
        .target(name: "RecoveryCore"),
        .executableTarget(name: "ihymns-keychain-recovery", dependencies: ["RecoveryCore"]),
        .testTarget(name: "RecoveryCoreTests", dependencies: ["RecoveryCore"])
    ]
)
