// UnsentChangesWords.swift
// IHFeatures
//
// ELI5: The one sentence that says "some of your changes have not reached your account", used by every screen that
// ends a sign-in on this device (deleting the account, signing a device out).
//
// DETAILED: #2300 phase A7. Pure. `doing` is the thing the person is about to do, as a sentence start
// ("Deleting your account", "Signing out"). The wording matches `AccountView.unsentMessage` (sign-out), which keeps
// its own copy of the same sentence; `tests/test-apple-devices-and-deletion.js` checks the two stay alike.
import Foundation

enum UnsentChangesWords {
    static func message(_ unsent: UnsentChanges, doing: String) -> String {
        if unsent.couldNotCount && unsent.total == 0 {
            return "We could not check whether some changes are still waiting to be sent. \(doing) now could lose them on this device."
        }
        let tail = unsent.couldNotCount ? " We could not check for others." : ""
        return "\(unsent.total) change(s) could not be sent. \(doing) now would lose them on this device.\(tail)"
    }
}
