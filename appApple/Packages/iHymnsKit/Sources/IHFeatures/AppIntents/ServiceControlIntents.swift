// ServiceControlIntents.swift
// IHFeatures/AppIntents
//
// ELI5: Four things you can say to Siri, put in a Shortcut, or give the iPhone Action button while a
// set-list service is open: "Next song", "Previous song", "What is next" and "Resume the service".
//
// DETAILED (#2305 phase A5; decisions D-037, D-038; public-domain titles D-017..D-020).
// Every step goes through `RemoteControlRelayHub.shared.performServiceStep`, the SAME function the Watch
// uses, which calls the pager's own step. Nothing here keeps a place of its own. With no service open, the
// step intents do nothing and say so. The only words spoken about a song come from
// `WatchServiceRun.nextLine`, already cleared by the pager for the public-domain rule, so a limited build
// says "Next: song 4 of 7" and no title. The intents do not read set lists, songs or the catalogue at all.
// Real Siri, the Action button and Shortcuts are NOT RUN here (they need a device).
#if os(iOS) || os(macOS) || os(visionOS)
import AppIntents
import IHLive

extension ServiceVoiceReply {
    /// The sentence to speak. Written as literals so each one can be translated on its own.
    var dialog: IntentDialog {
        switch self {
        case .noService:
            return "No service is open in iHymns. Open a set list and tap a song to start one."
        case .place(let position, let total, let nextLine):
            return "Song \(position) of \(total). \(nextLine)"
        case .movedUnknownPlace:
            return "Moved to the next song."
        case .atStart:
            return "This is the first song. There is no previous song."
        case .atEnd:
            return "This is the last song. There is no next song."
        }
    }
}

public struct NextSongInServiceIntent: AppIntent {
    public static let title: LocalizedStringResource = "Next Song in the Service"
    public static let description = IntentDescription("Moves the open set-list service to the next song.")
    public static let openAppWhenRun = false

    public init() {}

    @MainActor
    public func perform() async throws -> some IntentResult & ProvidesDialog {
        let reply = ServiceVoiceControl.reply(forStep: RemoteControlRelayHub.shared.performServiceStep(.next))
        return .result(dialog: reply.dialog)
    }
}

public struct PreviousSongInServiceIntent: AppIntent {
    public static let title: LocalizedStringResource = "Previous Song in the Service"
    public static let description = IntentDescription("Moves the open set-list service back one song.")
    public static let openAppWhenRun = false

    public init() {}

    @MainActor
    public func perform() async throws -> some IntentResult & ProvidesDialog {
        let reply = ServiceVoiceControl.reply(forStep: RemoteControlRelayHub.shared.performServiceStep(.previous))
        return .result(dialog: reply.dialog)
    }
}

public struct WhatIsNextInServiceIntent: AppIntent {
    public static let title: LocalizedStringResource = "What Is Next in the Service"
    public static let description = IntentDescription("Says which song you are on and what comes next, without moving.")
    public static let openAppWhenRun = false

    public init() {}

    @MainActor
    public func perform() async throws -> some IntentResult & ProvidesDialog {
        let reply = ServiceVoiceControl.reply(forLook: RemoteControlRelayHub.shared.serviceRun)
        return .result(dialog: reply.dialog)
    }
}

/// "Resume the service": brings an open service to the front and says where it is up to. With none open it
/// starts nothing (a service needs a set list the person chooses) and only opens the Set Lists tab.
public struct ResumeServiceIntent: AppIntent {
    public static let title: LocalizedStringResource = "Resume the Service"
    public static let description = IntentDescription("Opens the running set-list service, or your set lists if none is open.")
    public static let openAppWhenRun = true

    @Dependency private var navigationState: AppNavigationState

    public init() {}

    @MainActor
    public func perform() async throws -> some IntentResult & ProvidesDialog {
        let reply = ServiceVoiceControl.reply(forLook: RemoteControlRelayHub.shared.serviceRun)
        if reply == .noService {
            navigationState.libraryShelf = .setlists
            navigationState.go(to: .library)
            return .result(dialog: "No service is open. I've opened your set lists. Tap a song to start.")
        }
        return .result(dialog: reply.dialog)
    }
}
#endif
