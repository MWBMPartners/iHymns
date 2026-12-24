// TVPhoneSignInEnvironment.swift
// IHFeatures
//
// ELI5: Lets the TV's sign-in screen reach the remote-control receiver, so it can show "Ask
// <name>'s iPhone" without the sign-in screen having to know how the receiver works.
//
// DETAILED: S2 (#2334). `TVSettingsRemoteView` puts the TV's coordinator here; the Account and
// Sign in screens it opens read it. `nil` (nothing put there) simply means no phone button.
import SwiftUI

private struct TVRemoteCoordinatorKey: EnvironmentKey {
    static let defaultValue: TVRemoteControlCoordinator? = nil
}

extension EnvironmentValues {
    var tvRemoteCoordinator: TVRemoteControlCoordinator? {
        get { self[TVRemoteCoordinatorKey.self] }
        set { self[TVRemoteCoordinatorKey.self] = newValue }
    }
}
