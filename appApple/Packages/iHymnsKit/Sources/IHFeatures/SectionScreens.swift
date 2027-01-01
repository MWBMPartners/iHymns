// SectionScreens.swift
// IHFeatures
//
// ELI5: The Number and Shuffle sections, and the two buttons at the top of Home that lead to the
// places with no tab on an iPhone.
//
// DETAILED: #2580 (plan docs/plans/apple-number-shuffle-tabs.md section 5), D-074, D-246. A Shuffle
// tab never acts just because it was selected: it is a screen with a button.
import IHModels
import SwiftUI

#if !os(watchOS)
/// The Number screen as a section: the chosen song opens beside or over the keypad, so Back returns to it.
struct NumberSectionView: View {
    let rootViewModel: AppRootViewModel
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @State private var pickCount = 0

    var body: some View {
        NumberEntryView(rootViewModel: rootViewModel, onOpen: { id in
            pickCount += 1
            #if os(iOS)
            navigationState?.show(.song(id), in: .number)
            #else
            navigationState?.pendingDeepLink = .song(id)
            #endif
        })
        #if !os(tvOS)
        .sensoryFeedback(.impact(weight: .light), trigger: pickCount)
        #endif
    }
}

struct ShuffleSectionView: View {
    let rootViewModel: AppRootViewModel
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @State private var message: String?

    var body: some View {
        ContentUnavailableView {
            Label("Shuffle", systemImage: "shuffle")
        } description: {
            Text(message ?? "Open a random song.")
        } actions: {
            Button("Random Song") { shuffle(book: nil) }
                .buttonStyle(.borderedProminent)
                .controlSize(.large)
            Menu("From a Songbook") {
                ForEach(rootViewModel.availableSongbookAbbreviations, id: \.abbreviation) { book in
                    Button(book.name) { shuffle(book: book.abbreviation) }
                }
            }
        }
        .navigationTitle(RootSection.shuffle.title)
    }

    private func shuffle(book: String?) {
        Task {
            let outcome = await rootViewModel.shuffle(book: book, current: navigationState?.lastShuffledSong)
            if case .song(let song) = outcome {
                navigationState?.lastShuffledSong = song.songId
                navigationState?.pendingDeepLink = .song(song.songId)
            }
            if let spoken = outcome.spoken { AccessibilityNotification.Announcement(spoken).post() }
            message = outcome.message
        }
    }
}

#endif

extension View {
    /// Home's buttons for Settings and Live & TV (iPhone and iPad; the Mac and Vision sidebar has both).
    func homeSectionButtons() -> some View { modifier(HomeSectionButtons()) }
}

private struct HomeSectionButtons: ViewModifier {
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?

    func body(content: Content) -> some View {
        #if os(iOS)
        content.toolbar {
            ToolbarItem(placement: .topBarLeading) {
                Button { navigationState?.go(to: .settings) } label: {
                    Label(RootSection.settings.title, systemImage: "person.crop.circle")
                }
                .accessibilityIdentifier("home.settings")
            }
            // A section the person took out of the bar stays reachable.
            if let bar = navigationState?.phoneTabs, !TabPlan.withoutATab(bar: bar).isEmpty {
                ToolbarItem(placement: .primaryAction) {
                    Menu("More Places", systemImage: "square.grid.2x2") {
                        ForEach(TabPlan.withoutATab(bar: bar)) { section in
                            Button(section.title, systemImage: section.systemImage) { navigationState?.go(to: section) }
                        }
                    }
                    .accessibilityIdentifier("home.morePlaces")
                }
            }
            ToolbarItem(placement: .primaryAction) {
                Button { navigationState?.go(to: .live) } label: {
                    Label(RootSection.live.title, systemImage: RootSection.live.systemImage)
                }
                .accessibilityIdentifier("home.live")
            }
        }
        #else
        content
        #endif
    }
}
