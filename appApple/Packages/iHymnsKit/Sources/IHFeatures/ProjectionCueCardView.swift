// ProjectionCueCardView.swift
// IHFeatures
//
// ELI5: Two plain full-screen cards for the Apple TV's Live tab. One shows the name of a step that is not a
// song ("Prayer", "Sermon") in large letters, with "Step 4 of 7" and what comes next. The other says
// "Song not available" when this TV may not show the song the leader is on.
//
// DETAILED (#2341, plan F1, D-038 item 5, D-019 O5, rule #57): text styles only (Dynamic Type), colours from
// `IHProjectionPalette` through `ProjectionStyle`, so Increase Contrast works and the file passes
// `tests/test-apple-tv-projection.js`. Nothing here animates, so there is nothing for Reduce Motion to
// switch off. The unavailable card takes NO song data at all: it cannot show a title or an id even by
// mistake (`tests/test-apple-tv-service-follow.js` checks that this file's inputs stay that way).
import IHDesign
import SwiftUI

/// A step that is not a song, drawn large and centred. The caller hides it during a blackout or logo.
public struct ProjectionCueCardView: View {
    let title: String
    let countText: String
    let nextText: String
    let style: ProjectionStyle

    @Environment(\.colorSchemeContrast) private var colorSchemeContrast

    public init(title: String, countText: String, nextText: String, style: ProjectionStyle = .tv) {
        self.title = title
        self.countText = countText
        self.nextText = nextText
        self.style = style
    }

    private var palette: IHProjectionPalette {
        .palette(for: style.effectiveColourSet(increaseContrast: colorSchemeContrast == .increased))
    }

    public var body: some View {
        ZStack {
            palette.background.color.ignoresSafeArea()
            VStack(spacing: 28) {
                Text(countText)
                    .font(.title2.smallCaps().bold())
                    .foregroundStyle(palette.highlight.color)
                Text(title)
                    .font(.largeTitle.bold())
                    .multilineTextAlignment(.center)
                    .minimumScaleFactor(0.5)
                    .foregroundStyle(palette.lyric.color)
                Text(nextText)
                    .font(.title3)
                    .foregroundStyle(palette.caption.color)
            }
            .padding(.horizontal, style.sideMargin)
            .padding(.vertical, style.verticalMargin)
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .center)
            .accessibilityElement(children: .combine)
        }
    }
}

/// The neutral screen for a song this TV may not show. Takes no song at all, on purpose.
public struct ProjectionSongUnavailableView: View {
    let style: ProjectionStyle

    @Environment(\.colorSchemeContrast) private var colorSchemeContrast

    public init(style: ProjectionStyle = .tv) { self.style = style }

    private var palette: IHProjectionPalette {
        .palette(for: style.effectiveColourSet(increaseContrast: colorSchemeContrast == .increased))
    }

    public var body: some View {
        ZStack {
            palette.background.color.ignoresSafeArea()
            Text("Song not available")
                .font(.largeTitle.bold())
                .multilineTextAlignment(.center)
                .foregroundStyle(palette.caption.color)
                .padding(.horizontal, style.sideMargin)
        }
        .accessibilityElement(children: .combine)
    }
}
