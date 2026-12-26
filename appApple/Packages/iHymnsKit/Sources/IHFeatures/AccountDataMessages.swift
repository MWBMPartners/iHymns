// AccountDataMessages.swift
// IHFeatures
//
// ELI5: The plain sentences the "Download my data" and "My requests" screens show. They are the app's own
// words, never the server's.
//
// DETAILED: #2300 phase A4, rule #35. Every refusal is read from `AccountRefusal` (HTTP status plus the machine
// reason word); the server's own sentence is never looked at. The download wording follows the privacy page
// (`includes/pages/privacy.php`, "Access & export your data"); the guard `tests/test-apple-account-data.js`
// checks the two share their key phrases.
import IHAPI
import IHModels

enum AccountDataMessages {
    // MARK: Download my data

    static let downloadIntro =
        "Download everything we hold about you: one file with your account details, favourites, set lists, settings and history. It never includes passwords, sign-in codes or keys. You can ask for it a few times an hour."

    static let downloadDeviceNote =
        "The app makes the file only so you can share or save it, and deletes its temporary copy as soon as you finish or cancel. The file holds personal details, so keep it somewhere safe."

    static let truncatedNotice =
        "Some parts were too large to fit, so this file is not complete. Each part that was cut short is marked as truncated inside the file."

    static let ready = "Your file is ready. Choose where to send or save it."
    static let saved = "Your data file was saved."
    static let cancelled = "Nothing was saved, and the temporary file was deleted."

    static let tooLarge =
        "Your data file is bigger than this app can handle (32 MB). Please use Settings, then Your data, on the iHymns website instead."
    static let couldNotWrite =
        "The file could not be prepared on this device. Check that it has free space and try again."
    static let couldNotSave = "The file could not be saved there. Please choose another place."

    static func downloadFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil:
            return "You're offline, or iHymns could not be reached. Check your connection and try again."
        case 401?:
            return "You are no longer signed in on this device. Sign in again, then try the download again."
        case 429?:
            return "You have asked for your data a few times already. Please wait an hour and try again."
        case 503?:
            return "Your data file could not be built just now. Please try again in a few minutes."
        default:
            return "Your data could not be downloaded. Please try again."
        }
    }

    // MARK: My requests

    static func requestsFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil:
            return "You're offline, or iHymns could not be reached. Check your connection and try again."
        case 401?:
            return "Sign in again to see the requests you have sent."
        case 429?:
            return "Too many requests just now. Please try again shortly."
        case 503?:
            return "iHymns is briefly unavailable. Please try again in a moment."
        default:
            return "Your requests could not be loaded. Please try again."
        }
    }

    static let noRequests = "You have not sent any requests yet. A song you ask for from the song list appears here."

    /// The status word. A word this app does not know reads as "Unknown", never the server's own text.
    static func statusLabel(_ status: SongRequestStatus) -> String {
        switch status {
        case .pending: "Pending"
        case .reviewed: "Reviewed"
        case .added: "Added"
        case .declined: "Declined"
        case .unknown: "Unknown"
        }
    }

    static func statusExplanation(_ request: MySongRequest) -> String {
        switch request.status {
        case .pending: "Waiting to be looked at."
        case .reviewed: "A curator has seen this and is working on it."
        case .added: request.canOpenSong ? "This song is now in the collection." : "This request has been added to the collection."
        case .declined: "We were not able to add this one."
        case .unknown: ""
        }
    }
}
