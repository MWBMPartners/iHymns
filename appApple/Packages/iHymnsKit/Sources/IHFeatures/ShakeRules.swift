// ShakeRules.swift
// IHFeatures
//
// ELI5: Decides whether a shake may shuffle.
//
// DETAILED: #2580, D-082, plan docs/plans/apple-number-shuffle-tabs.md section 6. Shaking is the
// iPhone's own Undo gesture, so a shake shuffles only when EVERY condition below holds. Pure, so each
// condition has its own test; the facts are gathered in `ShakeSupport.swift`.

/// What is true at the moment of a shake.
struct ShakeFacts: Equatable {
    var switchOn: Bool
    var systemShakeToUndoOn: Bool
    var appActive: Bool
    var editingText: Bool
    var somethingToUndo: Bool
    var sheetOrAlertOpen: Bool
    var inSetlistService: Bool
    var inLiveSession: Bool
    var onOutsideScreen: Bool
    var controllingTV: Bool
    var secondsSinceLast: Double?
}

enum ShakeRules {
    /// The shortest time between two shakes that count.
    static let minimumGap: Double = 2

    static func allows(_ facts: ShakeFacts) -> Bool {
        guard facts.switchOn, facts.systemShakeToUndoOn, facts.appActive else { return false }
        guard !facts.editingText, !facts.somethingToUndo, !facts.sheetOrAlertOpen else { return false }
        guard !facts.inSetlistService, !facts.inLiveSession, !facts.onOutsideScreen, !facts.controllingTV else { return false }
        return facts.secondsSinceLast.map { $0 >= minimumGap } ?? true
    }
}
