// AppRootViewModel+Launch.swift
// IHFeatures
//
// ELI5: What happens once when the app starts: first find the sign-in saved on the device, then ask
// the site. A signed-in person therefore gets their full song list straight away (#2607, D-261).
import IHAPI

extension AppRootViewModel {
    /// Brings back the saved sign-in, once per launch. Safe to call from every `.task {}`: a second
    /// caller waits for the same work. Song reads made meanwhile are held by the client until the
    /// sign-in is in place (`APIClient.markSignInKnown`).
    public func restoreSessionIfNeeded() async {
        if let running = launchRestore { return await running.value }
        let task = Task { await performLaunchRestore() }
        launchRestore = task
        await task.value
    }

    private func performLaunchRestore() async {
        startWatchingConnection()
        var restoreWorked = true
        do {
            // The site's device sign-in switch is asked for only when it is needed.
            try await sessionController.restoreFromStorage(askingDeviceSignIn: { [weak self] in
                await self?.askWhetherDeviceSignInIsOn() ?? false
            })
        } catch {
            restoreWorked = false
        }
        let signedIn = await isSignedInNow()
        // Signed in, the status is read once by `syncAfterSignIn` below, with the sign-in attached.
        if !signedIn { await loadAppStatus() }
        await settleLaunchContentScope(signedOut: restoreWorked && !signedIn)
        if signedIn {
            await syncAfterSignIn(interactive: false)
        }
        // The mirror may lag the actor by a hop; bring it level BEFORE saying the restore is finished, so a
        // signed-in launch is never mistaken for a signed-out one by anything that waits for this flag.
        sessionState = await sessionController.state
        hasFinishedSessionRestore = true
        // A saved sign-in that was not accepted: the account's favourites already read from the device are no longer
        // shown (they stay saved on the device and are read again when that person signs in).
        if !sessionState.isSignedIn { await refreshAccountState() }
    }

    private func askWhetherDeviceSignInIsOn() async -> Bool {
        await loadAppStatus()
        return appStatus?.deviceSignin ?? false
    }
}
