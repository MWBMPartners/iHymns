// AccountProfileMessages.swift
// IHFeatures
//
// ELI5: The plain sentences the Edit profile, Change password and Profile picture screens show when
// something is refused or done. They are the app's own words, never the server's.
//
// DETAILED: #2300 phase A3, rule #35. Every refusal is read from `AccountRefusal` (HTTP status plus the machine
// reason word). A refusal with no word is read by status alone. The server's own sentence is never looked at.
// The privacy lines match what `includes/pages/privacy.php` says about pictures; the guard
// `tests/test-apple-profile-screens.js` checks they share their key phrases.
import IHAPI

enum AccountProfileMessages {
    // MARK: Words shared by the three screens

    static let pausedHere =
        "Saving to accounts is paused on this site, so nothing was changed. Please try again later."

    private static func common(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil:
            return "You're offline, or iHymns could not be reached. Check your connection and try again."
        case 409? where refusal.isSavingPaused:
            return pausedHere
        case 429?, 423?:
            return "Too many attempts. Please wait a while and try again."
        case 503?:
            return "iHymns is temporarily unavailable. Please try again shortly."
        default:
            return "Something went wrong. Please try again."
        }
    }

    // MARK: Edit profile

    static func editProfile(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (400, .invalidEmail?):
            return "That email address does not look right. Please check it."
        case (400, _):
            return "Please give a display name, and prove it is you when you change your email address."
        case (401, .wrongPassword?):
            return "That password is not right. Please try again."
        case (401, .wrongEmailCode?):
            return "That code is not right, or it has run out. Ask for a new one."
        case (401, .reauthRequired?):
            return "To change your email address, please prove it is you with your password or a code we email you."
        case (401, _):
            return "iHymns could not confirm it is you. Please try again."
        case (409, .emailInUse?):
            return "That email address is already used by another account."
        case (409, .lastSignInMethod?):
            return "That would remove the only way you can sign in."
        case (429, _):
            return "Too many attempts. Please wait a while and try again."
        default:
            return common(refusal)
        }
    }

    static let emailCodeAsked = "We emailed a 6-digit code to your current address. Enter it below."

    static func emailCodeNotSent(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (403, .captchaRequired?):
            return "A code cannot be sent from here right now. Please use your password instead."
        default:
            return common(refusal)
        }
    }

    /// What to say after a save that changed the address: the new one is not yet confirmed.
    static func emailNotConfirmed(_ address: String) -> String {
        "We emailed a link to \(address). Until you open it, that address shows as not confirmed yet. We also told your old address."
    }

    static let savedProfile = "Your profile was saved."

    // MARK: Change password

    static let newPasswordsDiffer = "The two new passwords are not the same."
    static let sameAsOld = "Please choose a new password that is different from your current one."

    static func changePassword(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (400, _):
            return "Your new password needs to be between 8 and 128 characters long."
        case (429, _):
            return "Too many attempts. Please wait a while and try again."
        default:
            return common(refusal)
        }
    }

    static let wrongCurrentPassword = "Your current password is not right. Please try again."
    static let thisSignInEnded =
        "The sign-in on this device has ended, so the password was not changed. Sign out, sign in again, and then change it."
    static let passwordChanged =
        "Your password was changed. Your other devices were signed out and will need the new password. This device stays signed in."

    // MARK: Profile picture

    static func picture(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (_, .photoTooLarge?), (413, _):
            return "That picture is larger than 5 MB. Please choose a smaller one."
        case (_, .photoDimensions?):
            return "That picture is too large in width or height. Please choose a smaller one."
        case (_, .photoType?):
            return "Please choose a JPEG, PNG or WebP picture."
        case (_, .photoInvalid?), (_, .photoEmpty?), (_, .photoMissing?):
            return "That file could not be read as a picture. Please choose another."
        case (_, .photoUnavailable?):
            return "Photos are not switched on for this site yet."
        case (401, _):
            return "iHymns could not confirm it is you. Please try again."
        default:
            return common(refusal)
        }
    }

    static func pictureNotUsable(_ failure: AvatarPhotoPreparer.Failure) -> String {
        switch failure {
        case .empty: return "That file is empty. Please choose a picture."
        case .notAPicture: return "That file could not be read as a picture. Please choose a JPEG, PNG or WebP picture."
        case .tooLarge: return "That picture is larger than 5 MB. Please choose a smaller one."
        }
    }

    static let pictureLoadFailed = "That picture could not be opened. Please choose another."
    static let photoUploaded = "Your photo was saved. You now show as your photo."
    static let photoRemoved = "Your photo was removed. You now show as your initials."
    static let choiceSaved = "Your picture choice was saved."

    /// Shown when the choice is "upload" but no photo is held: it was taken down, or never finished.
    static let photoTakenDown =
        "Your photo is no longer on the site (an administrator may have removed it). You show as your initials. You can upload another photo."

    /// Same promises as the privacy page's picture paragraph.
    static let pictureIntro =
        "The round picture shown for you when you are signed in. Unless you choose otherwise it is your initials, drawn on this device. Choosing an outside service sends that service a scrambled form of your email address."
    static let photoExplanation =
        "A photo is kept on our servers. We accept JPEG, PNG or WebP pictures of up to 5 MB, and we redraw the picture as a small 512 pixel square, which removes any location data or other hidden information inside the file. Remove my photo erases it, and it is also erased if your account is deleted."
}
