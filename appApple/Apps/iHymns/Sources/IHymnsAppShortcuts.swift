// IHymnsAppShortcuts.swift
// iHymns (iOS / iPadOS / macOS / visionOS shell)
//
// ELI5: Tells iOS/macOS "here are the ten things you can ask Siri to do in
// iHymns, and here's every phrase that should trigger each one" — this is
// what makes "Hey Siri, open Amazing Grace in iHymns" (or the matching
// Shortcuts action) actually work, system-wide, without the app even being
// open.
//
// DETAILED: #1415 (App Intents / Siri / Shortcuts / Spotlight,
// `.claude/apple-native-strategy.md` §2.3#4). `IHymnsAppIntentsPackage`
// composes `IHFeaturesAppIntentsPackage` (`IHFeatures/AppIntents/
// AppIntentSupport.swift`) — Apple's documented multi-module App Intents
// registration (https://developer.apple.com/documentation/appintents/appintentspackage);
// this shell owns NO intent logic of its own, it only declares which
// package(s) exist and which phrases trigger which intent (this repo's
// modularity rule — the shell composes, `IHFeatures` implements). EVERY
// phrase below embeds `\(.applicationName)` (Apple's own App Shortcuts
// requirement: https://developer.apple.com/documentation/appintents/app-shortcuts) —
// Siri/Shortcuts rejects a phrase that omits it.
import AppIntents
import IHFeatures

/// Composes every `AppIntentsPackage` this app ships — today just
/// `IHFeatures`' own, but a future widget/watch-specific package would
/// extend `includedPackages` here rather than each app shell hand-rolling
/// its own registration.
struct IHymnsAppIntentsPackage: AppIntentsPackage {
    static var includedPackages: [any AppIntentsPackage.Type] {
        [IHFeaturesAppIntentsPackage.self]
    }
}

/// The ten App Shortcuts (Apple's limit is 10) this app exposes to Siri/Spotlight/the Shortcuts
/// app out of the box — no user setup required, unlike a custom Shortcut
/// the user builds themselves.
struct IHymnsAppShortcuts: AppShortcutsProvider {
    static var appShortcuts: [AppShortcut] {
        AppShortcut(
            intent: OpenSongIntent(),
            phrases: [
                "Open a song in \(.applicationName)",
                "Open \(\.$song) in \(.applicationName)"
            ],
            shortTitle: "Open a Song",
            systemImageName: "music.note.list"
        )
        AppShortcut(
            intent: PlaySongOfTheDayIntent(),
            phrases: [
                "Song of the Day in \(.applicationName)",
                "What's today's song in \(.applicationName)"
            ],
            shortTitle: "Song of the Day",
            systemImageName: "star"
        )
        AppShortcut(
            intent: StartServiceIntent(),
            phrases: [
                "Go live in \(.applicationName)",
                "Start a service in \(.applicationName)"
            ],
            shortTitle: "Go Live",
            systemImageName: "dot.radiowaves.left.and.right"
        )
        AppShortcut(
            intent: JoinServiceByCodeIntent(),
            phrases: [
                "Join a service in \(.applicationName)",
                "Join with a code in \(.applicationName)"
            ],
            shortTitle: "Join with a Code",
            systemImageName: "person.wave.2"
        )
        // #2305 A5: drive an open set-list service by voice, Shortcut or the Action button. Each phrase says
        // "song" or "service" so none can be mistaken for "Go live" above (that one hosts Live Follow).
        AppShortcut(
            intent: NextSongInServiceIntent(),
            phrases: [
                "Next song in \(.applicationName)",
                "Next hymn in \(.applicationName)"
            ],
            shortTitle: "Next Song",
            systemImageName: "forward.fill"
        )
        AppShortcut(
            intent: PreviousSongInServiceIntent(),
            phrases: [
                "Previous song in \(.applicationName)",
                "Go back a song in \(.applicationName)"
            ],
            shortTitle: "Previous Song",
            systemImageName: "backward.fill"
        )
        AppShortcut(
            intent: WhatIsNextInServiceIntent(),
            phrases: [
                "What is next in \(.applicationName)",
                "What song is next in \(.applicationName)"
            ],
            shortTitle: "What Is Next",
            systemImageName: "text.line.first.and.arrowtriangle.forward"
        )
        AppShortcut(
            intent: ResumeServiceIntent(),
            phrases: [
                "Resume the service in \(.applicationName)",
                "Continue the service in \(.applicationName)"
            ],
            shortTitle: "Resume Service",
            systemImageName: "play.circle"
        )
        // #2347 V1: find a song by some of its words. Siri asks "What words?" when none were said.
        AppShortcut(
            intent: SearchSongsIntent(),
            phrases: [
                "Search \(.applicationName)",
                "Find a song in \(.applicationName)"
            ],
            shortTitle: "Search for a Song",
            systemImageName: "magnifyingglass"
        )
        // #2347 V1: send a song to the connected TV; says "No TV is connected" until the phone link (R1) lands.
        AppShortcut(
            intent: ShowOnTVIntent(),
            phrases: [
                "Show on the TV in \(.applicationName)",
                "Show \(\.$song) on the TV in \(.applicationName)"
            ],
            shortTitle: "Show on the TV",
            systemImageName: "tv"
        )
    }
}
