// ServicePagerBar.swift
// IHFeatures
//
// ELI5: The strip along the bottom of a song while you page through a set list:
// a big Previous button, "3 of 7" with what is next, a List button to go back to
// the whole set list, and a big Next button. Every button is at least 44 points
// tall (Apple's minimum for a finger) and the strip re-flows for large text.
//
// DETAILED (#2305 phase A2, D-037): a plain view over values it is handed, no
// state of its own, so it can be previewed and tested. Titles arrive already
// filtered for the public-domain scope (`ServicePaging.visibleTitle`), so this
// view can never show a title it should not. Dynamic Type: from the accessibility
// sizes up the three controls stack in a column instead of a row.
import SwiftUI

struct ServicePagerBar: View {
    let positionLabel: String
    let nextLine: String
    let previousTitle: String?
    let nextTitle: String?
    let hasPrevious: Bool
    let hasNext: Bool
    let onPrevious: () -> Void
    let onNext: () -> Void
    let onList: () -> Void

    @Environment(\.dynamicTypeSize) private var typeSize

    var body: some View {
        VStack(spacing: 8) {
            VStack(spacing: 2) {
                Text("Song \(positionLabel)")
                    .font(.headline)
                Text(nextLine)
                    .font(.subheadline)
                    .foregroundStyle(.secondary)
                    .lineLimit(2)
                    .multilineTextAlignment(.center)
            }
            .accessibilityElement(children: .combine)
            .accessibilityLabel("Song \(positionLabel). \(nextLine)")

            if typeSize.isAccessibilitySize {
                VStack(spacing: 8) { controls }
            } else {
                HStack(spacing: 8) { controls }
            }
        }
        .padding(.horizontal)
        .padding(.vertical, 10)
        .background(barBackground)
    }

    /// `.bar` material is unavailable on tvOS and watchOS (this screen compiles there but is never the main path).
    private var barBackground: some ShapeStyle {
        #if os(tvOS) || os(watchOS)
        AnyShapeStyle(.regularMaterial)
        #else
        AnyShapeStyle(.bar)
        #endif
    }

    @ViewBuilder
    private var controls: some View {
        Button(action: onPrevious) {
            Label(previousTitle ?? "Previous", systemImage: "chevron.left")
                .lineLimit(2)
                .frame(maxWidth: .infinity, minHeight: 44)
        }
        .disabled(!hasPrevious)
        .accessibilityLabel(previousTitle.map { "Previous song, \($0)" } ?? "Previous song")
        .accessibilityIdentifier("service-previous")
        // Hardware keyboard on iPad / Mac (#2305 A5): the same bare arrows the songbook pager uses. A disabled
        // button ignores its key, so the arrow does nothing on the first or last song. Not on tvOS / watchOS.
        #if !os(tvOS) && !os(watchOS)
        .keyboardShortcut(.leftArrow, modifiers: [])
        #endif

        Button(action: onList) {
            Label("List", systemImage: "list.bullet")
                .frame(minWidth: 44, minHeight: 44)
        }
        .accessibilityLabel("Show the set list")
        .accessibilityIdentifier("service-list")

        Button(action: onNext) {
            Label(nextTitle ?? "Next", systemImage: "chevron.right")
                .labelStyle(TrailingIconLabelStyle())
                .lineLimit(2)
                .frame(maxWidth: .infinity, minHeight: 44)
        }
        .disabled(!hasNext)
        .accessibilityLabel(nextTitle.map { "Next song, \($0)" } ?? "Next song")
        .accessibilityIdentifier("service-next")
        #if !os(tvOS) && !os(watchOS)
        .keyboardShortcut(.rightArrow, modifiers: [])
        #endif
    }
}

private struct TrailingIconLabelStyle: LabelStyle {
    func makeBody(configuration: Configuration) -> some View {
        HStack(spacing: 6) {
            configuration.title
            configuration.icon
        }
    }
}
