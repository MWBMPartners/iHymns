// ShowOnTVIntent.swift
// IHFeatures/AppIntents
//
// ELI5: "Show this song on the TV in iHymns". Until the phone can really talk to a TV (phase R1), it says
// "No TV is connected" instead of pretending.
//
// DETAILED (#2347, V1; D-044). The hand-off itself needs R1's remote link. NO transport is invented here:
// `ShowOnTVHandOff.connectedTV` is the single seam, and it reports no TV until R1 replaces it. The
// song choice goes through `SongEntity` (the filtered search), so a hidden song can never be sent.
#if os(iOS) || os(macOS) || os(visionOS)
import AppIntents

/// The one place R1 plugs in. Returns the connected TV's name, or `nil` when none is connected.
enum ShowOnTVHandOff {
    @MainActor static var connectedTV: String? { nil }
}

public struct ShowOnTVIntent: AppIntent {
    public static let title: LocalizedStringResource = "Show on the TV"

    @Parameter(title: "Song")
    public var song: SongEntity

    public init() {}
    public init(song: SongEntity) { self.song = song }

    @MainActor
    public func perform() async throws -> some IntentResult {
        guard ShowOnTVHandOff.connectedTV != nil else { throw AppIntentGateError.noTVConnected }
        // R1 will send `song.id` to the TV here.
        return .result()
    }
}
#endif
