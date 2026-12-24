// TVNowShowingBar.swift
// IHFeatures
//
// ELI5: A small bar at the bottom of every screen that says what is on the TV right now, with
// "previous" and "next" buttons, while the phone is linked to a TV. It is hidden when no TV is linked.
//
// DETAILED: R1 (#2345). It reads `RemoteLinkController.shared` only; it never builds a link and its
// disappearing never ends one (guard: `tests/test-apple-show-on-tv.js`). The song name comes from
// this phone's own list (`RemoteAppearanceRules.displayTitle`): "Song not available" when this
// account may not see the song. Buttons are at least 44 points high; VoiceOver reads the bar as one
// sentence and the two buttons by name.
import IHDesign
import IHModels
import SwiftUI

public struct TVNowShowingBar: View {
    let rootViewModel: AppRootViewModel
    private let link = RemoteLinkController.shared

    public init(rootViewModel: AppRootViewModel) { self.rootViewModel = rootViewModel }

    public var body: some View {
        if let showing = link.nowShowing {
            HStack(spacing: 12) {
                Image(systemName: "appletv").accessibilityHidden(true)
                VStack(alignment: .leading, spacing: 2) {
                    Text(showing.tvName).font(.subheadline.weight(.semibold))
                    Text(subtitle(showing)).font(.caption).foregroundStyle(.secondary).lineLimit(1)
                }
                .accessibilityElement(children: .combine)
                Spacer(minLength: 8)
                if showing.link == .connected {
                    Button { link.previousSection() } label: {
                        Image(systemName: "backward.fill").frame(minWidth: 44, minHeight: 44)
                    }
                    .accessibilityLabel("Previous section on the TV")
                    Button { link.nextSection() } label: {
                        Image(systemName: "forward.fill").frame(minWidth: 44, minHeight: 44)
                    }
                    .accessibilityLabel("Next section on the TV")
                } else {
                    ProgressView().accessibilityLabel("Connecting")
                }
            }
            .padding(.horizontal, 14)
            .padding(.vertical, 4)
            .background(.thinMaterial, in: RoundedRectangle(cornerRadius: 14))
            .padding(.horizontal, 12)
        }
    }

    private func subtitle(_ showing: RemoteLinkController.NowShowing) -> String {
        switch showing.link {
        case .connecting: return "Connecting…"
        case .reconnecting: return "Reconnecting…"
        case .connected:
            guard showing.songId != nil else { return "Nothing on the screen" }
            var songs: [SongSummary]?
            if case .loaded(let loaded) = rootViewModel.catalogueLoadState { songs = loaded }
            return RemoteAppearanceRules.displayTitle(for: showing.songId, in: songs) ?? "Loading song name…"
        }
    }
}
