// ShowOnTVIntent.swift
// IHFeatures/AppIntents
//
// ELI5: "Show this song on the TV in iHymns". Siri and Shortcuts hand the song to the SAME link the
// "Show on TV" buttons use. With no TV paired it says so; if the TV needs a question answered
// (which TV, replace the song somebody else chose) it says what to do and leaves the question in the app.
//
// DETAILED (#2347 V1, #2345 R1; D-044). R1 replaced V1's placeholder seam: `ShowOnTVHandOff` now
// reads the real link (`RemoteLinkController.shared`) and the intent runs the real flow
// (`showOnTV(_:interactive:false…)`: read first, send once). The song choice goes through `SongEntity`
// (the filtered search), so a hidden song can never be sent. Siri never replaces another phone's song
// without the person confirming in the app.
#if os(iOS) || os(macOS) || os(visionOS)
import AppIntents
import IHModels

/// Reports the connected TV, for the checks Siri and the tests make.
enum ShowOnTVHandOff {
    @MainActor static var connectedTV: String? { RemoteLinkController.shared.connectedTVName }

    /// What Siri says for each answer (pure, so it is tested without Siri).
    static func dialog(for result: RemoteLinkController.ShowOnTVResult) -> String {
        switch result {
        case .shown: return "Showing it on the TV."
        case .busy: return "Already sending a song to the TV. Try again in a moment."
        case .needs(let prompt):
            switch prompt {
            case .noTV: return "No TV is paired. Pair one in iHymns, in the Live tab under TV Remote."
            case .chooseTV: return "More than one TV is paired. Open iHymns and choose which one."
            case .confirmReplace(let tv, _): return "\(tv) is showing another song. Open iHymns to replace it."
            case .notAvailable(let tv): return "\(tv) is not signed in for this song. Sign it in from its Settings."
            case .unreachable(let tv): return "I could not reach \(tv ?? "the TV")."
            case .notConfirmed(let tv, _): return "\(tv) did not confirm the song, and I did not send it again."
            }
        }
    }
}

public struct ShowOnTVIntent: AppIntent {
    public static let title: LocalizedStringResource = "Show on the TV"

    @Parameter(title: "Song")
    public var song: SongEntity

    public init() {}
    public init(song: SongEntity) { self.song = song }

    @MainActor
    public func perform() async throws -> some IntentResult & ProvidesDialog {
        guard let songId = SongID(rawValue: song.id) else { throw AppIntentGateError.songNotFound }
        let link = RemoteLinkController.shared
        await link.prepare()
        guard link.hasPairedTV else { throw AppIntentGateError.noTVConnected }
        let result = await link.showOnTV(songId, interactive: false, confirmedReplace: false)
        return .result(dialog: IntentDialog(stringLiteral: ShowOnTVHandOff.dialog(for: result)))
    }
}
#endif
