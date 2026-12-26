// AccountDeletionRules.swift
// IHFeatures
//
// ELI5: The words and the rules for deleting an account: when the "Delete in 30 days" choice is offered, what to say
// after it is asked for (the date, and how to cancel), and what to say for each way the server can say no.
//
// DETAILED: #2300 phase A7 (the web's W10, decisions D-035 and D-049). Pure, so the tests can pin every sentence.
//   * "Delete in 30 days" is offered ONLY where `app_status` says `accountDeletion` is true (an app newer than the server
//     keeps the older single "Delete now"; the app sends `when` only for the 30-day choice, so a server that does not know
//     `when` is never sent one).
//   * The server's `graceOffered` in its 409 answer comes from the same function as `app_status.accountDeletion`
//     (`accountDeletionActiveHere()` in `api.php`), so the app reads it from `app_status` and words the refusal to match.
//   * Every refusal is worded from HTTP status plus the machine reason word (`AccountRefusal`), never the server's sentence
//     (rule #35). 409 `recent_account_help` is the 7-day hold after a password reset or an email change (D-049).
//   * The due date is the UTC date, with the label "(UTC)", as the web and the reminder email say it.
import Foundation
import IHAPI
import IHModels

public enum AccountDeletionRules {
    // MARK: What is offered

    /// Is the 30-day choice offered? Only where the site says so.
    public static func offersThirtyDay(_ status: AppStatus?) -> Bool { status?.accountDeletion == true }

    /// The choice that is ticked first: the 30-day one where it is offered, otherwise "now".
    public static func defaultChoice(offersThirtyDay: Bool) -> AccountDeleteWhen { offersThirtyDay ? .grace : .now }

    // MARK: Words on the screen

    public static let screenTitle = "Delete Account"
    /// Shown after "Send Code" is pressed (the app's own words, never the site's sentence).
    public static func codeSentNotice(email: String) -> String { "If \(email) is the address on your account, a code is on its way." }
    public static let thirtyDayLabel = "Delete in 30 days"
    public static let nowLabel = "Delete now"

    public static let thirtyDayExplanation =
        "Your account is kept for 30 days, then deleted for good. Signing in again before then cancels the deletion and keeps everything. You are signed out of every device now."
    public static let nowExplanation =
        "Your profile, favourites, set lists and everything else attached to your account are deleted straight away. This cannot be undone."

    public static let warningLine = "Deleting an account removes your profile, favourites, set lists and all other data attached to it."

    public static func confirmTitle(_ choice: AccountDeleteWhen) -> String {
        choice == .grace ? "Delete in 30 days?" : "Delete now?"
    }

    public static func confirmMessage(_ choice: AccountDeleteWhen) -> String {
        choice == .grace
            ? "Your account will be deleted in 30 days. Sign in before then to cancel. You will be signed out of every device now."
            : "Your account and everything in it will be deleted now. This cannot be undone."
    }

    public static let deletedTitle = "Account Deleted"
    public static let deletedLine = "Your account has been deleted."
    public static let scheduledTitle = "Your Account Is Scheduled for Deletion"

    // MARK: After the server says yes

    /// "Your account will be deleted on 25 January 2027 (UTC). Sign in before then to cancel. ..." The reminder sentence
    /// depends on whether there is an email address to send it to; with none, the person is asked to write the date down.
    public static func scheduledMessage(dueAt: String?, hasEmail: Bool) -> String {
        let when = ServerTimestamp.parse(dueAt).map(ServerTimestamp.utcDateText) ?? "the date 30 days from now"
        let reminder = hasEmail
            ? "We will email you a reminder 3 days before."
            : "We have no email address for you, so we can't remind you. Write this date down."
        return "Your account will be deleted on \(when). Sign in before then to cancel. \(reminder)"
    }

    /// Shown after a sign-in that cancelled a waiting deletion (the server's `deletion_cancelled`).
    public static let welcomeBackTitle = "Welcome back"
    public static let welcomeBackMessage = "Your deletion was cancelled. Your account and everything in it are kept."

    // MARK: Refusals

    /// What to say when the server (or the network) said no. Chosen by status plus reason word. `graceOffered` is whether
    /// "Delete in 30 days" can be chosen on this site right now.
    public static func failureMessage(_ refusal: AccountRefusal, graceOffered: Bool) -> String {
        guard let status = refusal.status else {
            // The connection can drop AFTER the server finished, so "nothing changed" would not be honest here.
            return "The connection was cut off or iHymns could not be reached, so we cannot tell whether your account was deleted. To find out, try signing in again: if you can sign in, your account is still there and you can try again; if you cannot, it has been deleted."
        }
        switch status {
        case 400:
            if refusal.reason == .invalidWhen {
                return "That choice was not understood. Nothing has been changed. Close this screen and try again."
            }
            return "Enter your password, or ask for an emailed code, so we know it is really you."
        case 401:
            return "That did not match. Check your password or code and try again. Nothing has been changed."
        case 403:
            return "That could not be done from here. Nothing has been changed. Try again."
        case 409:
            switch refusal.reason {
            case .recentAccountHelp?:
                return graceOffered
                    ? "Your password was reset or your email address was changed in the last 7 days, so \"Delete now\" is not available yet. You can choose \"Delete in 30 days\" instead, or try again in a few days."
                    : "Your password was reset or your email address was changed in the last 7 days, so \"Delete now\" is not available yet. Please try again in a few days, or contact the iHymns team."
            case .graceUnavailable?:
                return "\"Delete in 30 days\" is not available on this site right now. Nothing has been changed. You can try again later, or choose \"Delete now\"."
            case .accountWritesOffHere?:
                return "Saving to accounts is paused on this site right now, so your account cannot be deleted from here yet. Please try again later."
            default:
                return "You are the only administrator. Make someone else an administrator first, then delete your account."
            }
        case 429:
            return "Too many attempts. Please wait a little while and try again."
        case 503:
            return "Deleting accounts is not available right now. Nothing has been changed. Please try again later."
        default:
            // A gateway timing out can answer AFTER the server finished; only the server's own refusals mean "nothing changed".
            if status > 500 {
                return "The connection was cut off while we were deleting your account, so we cannot tell whether it was deleted. To find out, try signing in again: if you can sign in, your account is still there and you can try again; if you cannot, it has been deleted."
            }
            return "Your account could not be deleted. Nothing has been changed. Please try again."
        }
    }

    /// The words for "your changes have not reached your account" when deleting (the same question as sign-out).
    public static func unsentMessage(_ unsent: UnsentChanges) -> String {
        UnsentChangesWords.message(unsent, doing: "Deleting your account")
    }
}
