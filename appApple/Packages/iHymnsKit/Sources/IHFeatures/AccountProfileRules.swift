// AccountProfileRules.swift
// IHFeatures
//
// ELI5: The checks the Edit profile and Change password screens make on the device before asking the server,
// so a typo is caught without a trip. The server still decides.
//
// DETAILED: #2300 phase A3. Display name: the server trims it and keeps at most 100 characters
// (`auth_update_profile`). New password: 8 to 128 characters (`auth_change_password`), the same limits
// `AccountFormRules` states for sign-up. Email: the same loose shape check as sign-up. Pure and free of screens.
import Foundation

enum AccountProfileRules {
    static let maxDisplayNameLength = 100

    static func trimmedDisplayName(_ raw: String) -> String {
        String(raw.trimmingCharacters(in: .whitespacesAndNewlines).prefix(maxDisplayNameLength))
    }

    static func displayNameProblem(_ raw: String) -> String? {
        trimmedDisplayName(raw).isEmpty ? "Please give a display name." : nil
    }

    /// Has the address changed? Compared without case or surrounding spaces, as the server does.
    static func emailChanged(old: String?, new: String) -> Bool {
        AccountFormRules.normalisedEmail(old ?? "") != AccountFormRules.normalisedEmail(new)
    }

    static func changePasswordProblem(current: String, new: String, again: String) -> String? {
        if current.isEmpty { return "Please enter your current password." }
        if let problem = AccountFormRules.passwordProblem(new) { return problem }
        if new != again { return AccountProfileMessages.newPasswordsDiffer }
        if new == current { return AccountProfileMessages.sameAsOld }
        return nil
    }
}
