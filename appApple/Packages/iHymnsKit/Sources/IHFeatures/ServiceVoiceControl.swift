// ServiceVoiceControl.swift
// IHFeatures
//
// ELI5: The plain sentences Siri and Shortcuts say when you ask iHymns to go to the next song, the
// previous song, or tell you what is next. This file only decides WHICH sentence to say. It never moves
// anything itself and it never knows a song title.
//
// DETAILED (#2305 phase A5; decisions D-037, D-038; public-domain titles D-017..D-020; rules #51, #57).
// The place comes from `WatchServiceRun`, the SAME already-filtered value the Apple Watch gets from the
// pager: "Song 3 of 7" plus a next line that is "Next: <title>" only where this build may show the title,
// otherwise "Next: song 4 of 7". This file never reads a set list, a song or a catalogue, so it cannot
// speak a title the pager did not already clear. Steps are made by `RemoteControlRelayHub.performServiceStep`,
// the one function the buttons, swipe, watch and pencil all end up at; this file only words the answer.
// Pure value logic, so `swift test` runs the real code.
import IHLive

/// What to say after a Siri / Shortcuts request about the running service.
enum ServiceVoiceReply: Sendable, Equatable {
    /// No set-list service is open, so nothing was done.
    case noService
    /// A place to read out ("Song 3 of 7. Next: song 4 of 7."), after a move or a look.
    case place(position: Int, total: Int, nextLine: String)
    /// It moved but the place is not known yet (the pager had not published it).
    case movedUnknownPlace
    /// Already on the first song, so nothing moved.
    case atStart
    /// Already on the last song, so nothing moved.
    case atEnd
}

enum ServiceVoiceControl {
    /// The words for a step that was just attempted.
    static func reply(forStep outcome: RemoteControlRelayHub.ServiceStepOutcome) -> ServiceVoiceReply {
        switch outcome {
        case .noService: return .noService
        case .atStart: return .atStart
        case .atEnd: return .atEnd
        case .moved(let run):
            guard let run else { return .movedUnknownPlace }
            return .place(position: run.position, total: run.total, nextLine: run.nextLine)
        }
    }

    /// The words for a look at the service without moving it ("what is next?", "resume").
    static func reply(forLook run: WatchServiceRun?) -> ServiceVoiceReply {
        guard let run else { return .noService }
        return .place(position: run.position, total: run.total, nextLine: run.nextLine)
    }
}
