// AppRootViewModel+Launch.swift
// IHFeatures
//
// ELI5: What happens once when the app starts: first find the sign-in saved on the device, then ask
// the site. A signed-in person therefore gets their full song list straight away (#2607, D-261).
import IHAPI

/// Who the app thinks is there, and the launch restore.
struct LaunchState {
    var restore: Task<Void, Never>?
    /// True once a lookup that worked, a sign-in or a sign-out has said who is signed in. Until then
    /// the "what may this reader see" word is not acted on (#2602, D-257).
    var knowsWhoIsSignedIn = false
    /// The sign-in that the song list in memory belongs to.
    var reader: APIClient.SignIn?
    var readerChange = 0
    /// How long sign-out waits for the site to say what the signed-out person may see.
    var quickStatusLimit = Duration.seconds(5)
}

extension AppRootViewModel {
    /// Goes up when the person changes, so a screen knows to start again.
    public var readerChange: Int { launch.readerChange }

    /// Remembers whose song list is in memory. If the person has changed, drops it and fetches it
    /// again if a screen had asked for one. The first call only remembers.
    func noteReader() async {
        let now = await apiClient.currentSignIn()
        guard let before = launch.reader else {
            launch.reader = now
            return
        }
        guard before != now else { return }
        launch.reader = now
        var wanted = true
        if case .idle = catalogueLoadState { wanted = false }
        await discardCatalogue()
        launch.readerChange += 1
        if wanted { startCatalogueLoad() }
    }

    /// Brings back the saved sign-in, once per launch. Safe to call from every `.task {}`: a second
    /// caller waits for the same work. Song reads made meanwhile are held by the client until the
    /// sign-in is in place (`APIClient.markSignInKnown`).
    public func restoreSessionIfNeeded() async {
        if let running = launch.restore { return await running.value }
        let task = Task { await performLaunchRestore() }
        launch.restore = task
        await task.value
    }

    private func performLaunchRestore() async {
        startWatchingConnection()
        var restoreWorked = true
        var rejected = false
        do {
            // The site's device sign-in switch is asked for only when it is needed.
            rejected = try await sessionController.restoreFromStorage(askingDeviceSignIn: { [weak self] in
                guard let self else { return nil }
                return await self.askWhetherDeviceSignInIsOn()
            })
        } catch {
            restoreWorked = false
        }
        launch.knowsWhoIsSignedIn = restoreWorked
        await noteReader()
        // A saved sign-in that is no longer accepted is a sign-out, with the same clearing.
        if rejected { await clearContentScopeAtSignOut() }
        if await isSignedInNow() {
            // The status is read once, with the sign-in attached.
            await syncAfterSignIn(interactive: false)
        } else if !rejected || appStatus == nil {
            await loadAppStatus()
        }
        // The mirror may lag the actor by a hop; bring it level BEFORE saying the restore is finished, so a
        // signed-in launch is never mistaken for a signed-out one by anything that waits for this flag.
        sessionState = await sessionController.state
        hasFinishedSessionRestore = true
        // A saved sign-in that was not accepted: the account's favourites already read from the device are no longer
        // shown (they stay saved on the device and are read again when that person signs in).
        if !sessionState.isSignedIn { await refreshAccountState() }
    }

    /// `nil` when the site could not be asked.
    private func askWhetherDeviceSignInIsOn() async -> Bool? {
        await loadAppStatus()?.deviceSignin
    }
}
