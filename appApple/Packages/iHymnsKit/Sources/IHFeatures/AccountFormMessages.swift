// AccountFormMessages.swift
// IHFeatures
//
// ELI5: Turns "which status, which reason word" into a plain sentence for the
// Create account and Forgot password screens. The words shown are the app's
// own, never the server's sentence.
//
// DETAILED: #2300 phase A2, rule #35. Decisions use `AccountRefusal` (HTTP status plus the machine
// `reason` word). A 400 or 409 with no reason word is read by its status alone, because the server gives no
// word for a bad username, a taken username or a taken email; the sentence is never looked at.
import IHAPI

enum AccountFormMessages {
    /// What to say when sign-up was refused.
    static func createAccount(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (400, .emailRequired?):
            return "Please give an email address, so we can help if you forget your password."
        case (400, _):
            return "Please check your username, email address and password, then try again."
        case (403, .captchaRequired?):
            return "Please complete the verification challenge and try again."
        case (403, _):
            return "Making your own account is switched off on this site. Ask your church admin to make one for you."
        case (409, _):
            return "That username or email address is already in use. Try another, or sign in instead."
        default:
            return common(refusal)
        }
    }

    /// What to say when asking for a reset link failed. (A success is never described by the server's words.)
    static func forgotPassword(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (403, .captchaRequired?):
            return "Please complete the verification challenge and try again."
        case (429, _):
            return "Too many requests. Please wait a while and try again."
        default:
            return common(refusal)
        }
    }

    /// The one sentence shown after asking for a link, whatever the account (so it tells nobody anything).
    static let forgotPasswordAnswer =
        "If that account has an email, a link is on its way. No email on your account? Ask your church admin."

    /// How the emailed link works, in plain words.
    static let forgotPasswordExplanation =
        "The email holds a link. It opens a page on the iHymns website in your web browser, where you choose a new password. Then come back here and sign in."

    static let createAccountSignInFailed =
        "Your account may have been made, but this device could not finish signing in. Go back and sign in with your username and password."

    private static func common(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil:
            return "You're offline, or iHymns could not be reached. Check your connection and try again."
        case 429?, 423?:
            return "Too many attempts. Please wait a while and try again."
        case 503?:
            return "iHymns is temporarily unavailable. Please try again shortly."
        default:
            return "Something went wrong. Please try again."
        }
    }
}
