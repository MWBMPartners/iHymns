// AccountDevicesRules.swift
// IHFeatures
//
// ELI5: The words and small rules for the "Your devices" list: how each device is named, what its second line says,
// what to say when a sign-out or a rename does not work.
//
// DETAILED: #2300 phase A7 (the web's `devices.js`). Pure and tested. Every refusal is worded from HTTP status plus the
// machine reason word (`AccountRefusal`, rule #35), never from the server's sentence.
import Foundation
import IHAPI
import IHAuth
import IHModels

public enum AccountDevicesRules {
    /// The server keeps a device name to 120 characters; the app trims to the same width so a name that is accepted
    /// here is never silently shortened there.
    public static let nameMaxLength = 120

    /// A name for the row. Never empty.
    public static func label(_ device: SignedInDevice) -> String {
        if let name = device.deviceName?.trimmingCharacters(in: .whitespacesAndNewlines), !name.isEmpty { return name }
        if let platform = device.platform?.trimmingCharacters(in: .whitespacesAndNewlines), !platform.isEmpty {
            return platform.capitalized + " device"
        }
        return "Unnamed device"
    }

    /// The small second line: platform, app version, and when it was last seen. Empty when there is nothing to say.
    public static func secondaryLine(_ device: SignedInDevice, now: Date = Date()) -> String {
        var parts: [String] = []
        if let platform = device.platform?.trimmingCharacters(in: .whitespacesAndNewlines), !platform.isEmpty { parts.append(platform) }
        if let version = device.appVersion?.trimmingCharacters(in: .whitespacesAndNewlines), !version.isEmpty { parts.append("v" + version) }
        if let seen = ServerTimestamp.parse(device.lastSeenAt ?? device.createdAt) {
            parts.append("Last seen " + ServerTimestamp.ageText(from: seen, now: now))
        }
        return parts.joined(separator: " · ")
    }

    /// A short note about how the sign-in was made, or nil. A TV paired with a code is true everywhere; the other two
    /// notes only make sense where each device has its own sign-in (`deviceSigninOn`).
    public static func kindNote(_ device: SignedInDevice, deviceSigninOn: Bool) -> String? {
        if device.issuedVia == "device_code" { return "Paired TV" }
        guard deviceSigninOn else { return nil }
        if device.issuedVia == "enrol" { return "Added automatically" }
        if !device.isCurrent, !device.boundToDevice, device.issuedVia != "cross_surface" {
            let platform = device.platform?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
            if platform == "apple" || platform.isEmpty { return "Older app version, may be shared by several of your Apple devices" }
        }
        return nil
    }

    /// The name as it will be sent: trimmed and cut to the server's width. Empty means "clear the custom name".
    public static func cleanName(_ raw: String) -> String {
        String(raw.trimmingCharacters(in: .whitespacesAndNewlines).prefix(nameMaxLength))
    }

    /// The row's one-line spoken description for VoiceOver (name, whether it is this device, the second line).
    public static func spokenSummary(_ device: SignedInDevice, now: Date = Date()) -> String {
        var parts = [label(device)]
        if device.isCurrent { parts.append("This device") }
        let second = secondaryLine(device, now: now)
        if !second.isEmpty { parts.append(second) }
        return parts.joined(separator: ". ")
    }

    // MARK: Refusals

    static let offline = "You're offline, or iHymns could not be reached. Check your connection and try again."

    public static func listFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil: return offline
        case 401?: return "You are no longer signed in on this device. Sign in again to see your devices."
        case 429?: return "Too many requests just now. Please try again shortly."
        default: return "Your devices could not be loaded. Please try again."
        }
    }

    public static func signOutFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil: return offline + " That device was not signed out."
        case 401?: return "You are no longer signed in on this device. Sign in again, then retry."
        case 404?: return "That device is already signed out."
        case 429?: return "Too many sign-out attempts. Please wait a while and try again."
        default: return "That device could not be signed out. Please try again."
        }
    }

    public static func renameFailure(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (nil, _): return offline + " The name was not changed."
        case (400?, _): return "That name could not be used. Please try a different one."
        case (401?, _): return "You are no longer signed in on this device. Sign in again, then retry."
        case (404?, _): return "That device is no longer signed in."
        case (409?, _) where refusal.isSavingPaused: return AccountProfileMessages.pausedHere
        case (409?, _): return "Renaming devices is not available on this site yet."
        case (429?, _): return "Too many rename attempts. Please wait a while and try again."
        default: return "That device could not be renamed. Please try again."
        }
    }

    /// Said when "Sign out everywhere" did not happen. Whatever the reason, this device is still signed in and the
    /// others were NOT signed out; the sentence always says so.
    public static let everywhereFailure =
        "Your other devices were not signed out, and you are still signed in here. Check your connection and try again."

    /// What to tell the person for each honest outcome of signing THIS device out, or out everywhere. Chosen from the
    /// error CASE, never from a sentence (the same words as the Account screen).
    public static func signOutOutcome(_ error: SessionControllerError, everywhere: Bool) -> String {
        switch error {
        case .couldNotRecordSignOut:
            return everywhere
                ? "Your sign-ins were ended, but this device could not save that. Tap Sign Out Everywhere again to finish."
                : "This device could not save your sign-out, so you are still signed in here. Please try again."
        case .signedOutButTokenNotRemoved:
            return everywhere
                ? "You were signed out everywhere. This device could not clear its saved sign-in, but it will not be used."
                : "You were signed out. This device could not clear its saved sign-in, but it will not be used."
        case .savedSignInRemovalInProgress:
            return "Wait for the saved sign-in to be removed and try again."
        case .automaticSignInDisabledButKeyNotRemoved:
            return "Automatic sign-in was turned off. This device could not remove the old key."
        }
    }
}
