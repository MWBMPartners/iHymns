// AppRootViewModel+Devices.swift
// IHFeatures
//
// ELI5: What the "Your devices" screen calls: the list of devices signed in to the account, signing one of them out,
// and giving one a name.
//
// DETAILED: #2300 phase A7 (the web's `devices.js`, plan Part 4). Thin pass-throughs to `apiClient`, like the other
// `AppRootViewModel+*.swift` files. Signing out ANOTHER device never touches this device's own sign-in or its local
// data. Signing out THIS device, and "Sign out everywhere", are NOT here: they are the existing `signOut(discardUnsent:)`
// and `signOutEverywhere(discardUnsent:)`, which send what is waiting and ask about the rest first (rule #54), so the
// devices screen cannot skip that question by calling something else. Words come from `AccountDevicesRules`.
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// Is the devices list offered? Only to a signed-in person, on a server that knows the account features.
    public var offersDevicesList: Bool { offersAccountScreens && sessionState.isSignedIn }

    /// The devices signed in to this account, newest first as the server sends them.
    func loadDevices() async throws -> [SignedInDevice] {
        try await apiClient.devicesList().devices
    }

    /// Signs ANOTHER device out. `id` is the short device id from the list, never a token. Never use this for the row
    /// marked "this device": that goes through `signOut(discardUnsent:)`.
    func signOutOtherDevice(id: String) async throws {
        try await apiClient.deviceSignout(id: id)
    }

    /// Names a device; an empty name clears it. Returns the name the server kept (nil when cleared).
    @discardableResult
    func renameDevice(id: String, name: String) async throws -> String? {
        let result = try await apiClient.deviceRename(id: id, name: AccountDevicesRules.cleanName(name))
        return result
    }
}
