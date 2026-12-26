// AccountFormRules.swift
// IHFeatures
//
// ELI5: The rules for a new account (how long a password must be, what a
// username may contain), checked on the device first so a typo is caught
// before the network. The server still decides; these only save a trip.
//
// DETAILED: #2300 phase A2. The numbers and characters are the ones `auth_register` states in
// `api.php` and `api-docs.yaml` (username 3 or more of a-z 0-9 _ - . after lower-casing; password 8 to
// 128; a well-formed email). Pure and free of screens so tests can call it. Messages are the app's own
// words (rule #35: never the server's sentence).
import Foundation

enum AccountFormRules {
    static let minUsernameLength = 3
    static let minPasswordLength = 8
    static let maxPasswordLength = 128

    /// The server lower-cases and trims usernames; so do we, before checking and before sending.
    static func normalisedUsername(_ raw: String) -> String {
        raw.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
    }

    static func normalisedEmail(_ raw: String) -> String {
        raw.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
    }

    static func usernameProblem(_ raw: String) -> String? {
        let name = normalisedUsername(raw)
        let allowed = name.unicodeScalars.allSatisfy { scalar in
            (scalar.value >= 97 && scalar.value <= 122) || (scalar.value >= 48 && scalar.value <= 57)
                || scalar == "_" || scalar == "-" || scalar == "."
        }
        if name.utf8.count < minUsernameLength || !allowed {
            return "Use at least 3 letters, numbers, dots, dashes or underscores for your username."
        }
        return nil
    }

    static func emailProblem(_ raw: String) -> String? {
        let email = normalisedEmail(raw)
        if email.isEmpty { return "Please give an email address, so we can help if you forget your password." }
        // One "@", something before it, a dot-separated name after it, no spaces. The server checks properly.
        let parts = email.split(separator: "@", omittingEmptySubsequences: false)
        let ok = parts.count == 2 && !parts[0].isEmpty && parts[1].contains(".")
            && !parts[1].hasPrefix(".") && !parts[1].hasSuffix(".") && !email.contains(" ")
        return ok ? nil : "That email address does not look right. Please check it."
    }

    static func passwordProblem(_ password: String) -> String? {
        if password.utf8.count < minPasswordLength || password.utf8.count > maxPasswordLength {
            return "Your password needs to be between 8 and 128 characters long."
        }
        return nil
    }

    /// The first thing wrong with a sign-up form, in screen order, or nil.
    static func createAccountProblem(username: String, email: String, password: String) -> String? {
        usernameProblem(username) ?? emailProblem(email) ?? passwordProblem(password)
    }
}
