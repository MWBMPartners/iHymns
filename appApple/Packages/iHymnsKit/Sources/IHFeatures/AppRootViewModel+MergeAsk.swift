// AppRootViewModel+MergeAsk.swift
// IHFeatures
//
// ELI5: What happens right after someone signs in: the app finds out who they are, opens their account on this device,
// and sends and reads what the account needs.
//
// DETAILED: #2300 step S6. The older "hold everything until the question is answered" machinery is gone: items made
// without an account are stored as the device's own, are never sent, and are never mixed into an account's items
// (`OfflineStore.moveDeviceItemsToAccount` is the only way they join one). The question itself comes back in step S7;
// until then nothing raises `mergeQuestion`. The two answers below are the plan's: "Add to My Account" moves the
// device's items to the open account as unsent and sends them; "Keep Only on This Device" (or closing the question)
// changes nothing.
import Foundation
import IHModels
import IHPersistence

extension AppRootViewModel {
    /// What a sign-in does after the person is known: opens the account on this device, then sends and reads.
    func syncAfterSignIn(interactive: Bool = false) async {
        await refreshCurrentUser()
        // #2280 — the kind of reader depends on who is signed in (a licence), so ask again now.
        await refreshContentScope()
        await refreshAccountState()
        await syncAccount()
        // PR 3b (I4): the shared settings, when the site has the new account sync switched on. A no-op otherwise.
        await syncProfileSettings()
        await refreshSyncStatus()
    }

    /// The person's answer (or the box being closed, which is `keepOnDevice`). Safe to call twice: the second call does nothing.
    public func answerMergeQuestion(_ choice: MergeChoice) async {
        let monitor = syncMonitor
        guard monitor.mergeQuestion != nil else {
            monitor.claimedChoice = nil
            monitor.isAnswering = false
            return
        }
        // The first answer pressed is the one carried out; the other cannot start while it runs.
        if let claimed = monitor.claimedChoice, claimed != choice || monitor.answerRunning { return }
        guard !monitor.answerRunning else { return }
        monitor.claimedChoice = choice
        monitor.isAnswering = true
        monitor.answerRunning = true
        defer {
            monitor.claimedChoice = nil
            monitor.isAnswering = false
            monitor.answerRunning = false
        }
        monitor.mergeQuestion = nil
        guard choice == .add, case .open(let account) = await refreshAccountState() else { return }
        if let snapshot = try? await offlineStore.moveDeviceItemsToAccount(accountId: account.accountId) { show(snapshot) }
        await syncAccount()
    }

    /// Claims the answer at once (before any waiting), then carries it out. The buttons call this, so closing the box
    /// afterwards cannot start the other answer.
    public func submitMergeAnswer(_ choice: MergeChoice) {
        let monitor = syncMonitor
        guard monitor.mergeQuestion != nil, monitor.claimedChoice == nil else { return }
        monitor.claimedChoice = choice
        monitor.isAnswering = true
        Task { await answerMergeQuestion(choice) }
    }
}
