// TVSignInText.swift
// IHFeatures
//
// ELI5: The exact words on the TV's sign-in screens, kept in one place so they can be tested
// and so no screen ever types a web address of its own.
//
// DETAILED: S1 (#2333). Wording is neutral and about what the person can do, never about how
// the sign-in is protected. The web address shown is whatever the server returned.
import Foundation
import IHAuth

enum TVSignInText {
    static let accountFootnote = "Anyone using this TV can open the songs your account allows."
    static let signedOutSummary = "Sign in to open the songs your account allows."

    /// "Scan with your phone, or go to ihymns.app/link": the address is the server's, minus the scheme.
    static func instruction(address: String) -> String {
        "Scan with your phone, or go to \(displayAddress(address))"
    }

    /// The server's address without `https://` (shorter to read from the sofa). Never invents an address.
    static func displayAddress(_ address: String) -> String {
        for scheme in ["https://", "http://"] where address.lowercased().hasPrefix(scheme) {
            return String(address.dropFirst(scheme.count))
        }
        return address
    }

    /// The code read out letter by letter for VoiceOver ("A B C D dash E F G H").
    static func spokenCode(_ code: String) -> String {
        code.map { $0 == "-" ? "dash" : String($0) }.joined(separator: " ")
    }

    /// What to say after "Ask <phone>" was pressed, given how many phones were asked (S2, #2334).
    static func askedPhone(count: Int) -> String {
        count > 0
            ? "Asked. Check your phone and tap Approve."
            : "No paired phone is connected right now. Open iHymns on your phone, or scan the picture."
    }

    /// What to say for each state that is not "waiting" (or `nil` when the state shows a code).
    static func message(for state: DeviceCodeSignInState) -> String? {
        switch state {
        case .idle, .starting: return "Getting a code…"
        case .waiting: return nil
        case .approved: return "Approved. Signing in…"
        case .signedIn: return "You are signed in."
        case .denied: return "That sign-in was refused on the phone."
        case .unavailable: return "Signing in on this TV is not available here."
        case .offline: return "Can't reach iHymns right now. Trying again…"
        case .failed: return "Something went wrong. Try again."
        }
    }
}
