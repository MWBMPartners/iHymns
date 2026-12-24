// TVShelfRow.swift
// IHFeatures
//
// ELI5: One shelf on the TV Home: a heading and a row of big tiles you glide along with the remote,
// plus the tile look (lifts and gains an outline when the remote is on it).
//
// DETAILED: H1 (#2343). Focus is Apple's own focus engine: each row is a `focusSection()` so Up and
// Down move between rows sensibly even when rows have different lengths. Tiles are about 3 m readable
// (large text styles, high contrast). When Reduce Motion is on the tile does not scale or animate; the
// outline alone shows where focus is.
import IHDesign
import SwiftUI

struct TVShelfRow<Content: View>: View {
    let title: String
    @ViewBuilder var content: () -> Content

    var body: some View {
        VStack(alignment: .leading, spacing: 20) {
            Text(title)
                .font(.title2.bold())
                .accessibilityAddTraits(.isHeader)
            ScrollView(.horizontal, showsIndicators: false) {
                LazyHStack(spacing: 32) { content() }
                    .padding(.vertical, 24)   // room for the lift and shadow
                    .padding(.horizontal, 4)
            }
        }
        #if os(tvOS)
        .focusSection()   // tvOS only: the API does not exist on iOS or watchOS, which build this file too
        #endif
    }
}

/// Lifts a tile, adds an outline and a shadow while focused. No scale or animation under Reduce Motion.
struct TVTileButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        TVTileBody(configuration: configuration)
    }

    private struct TVTileBody: View {
        let configuration: ButtonStyleConfiguration
        @Environment(\.isFocused) private var isFocused
        @Environment(\.accessibilityReduceMotion) private var reduceMotion

        var body: some View {
            configuration.label
                .clipShape(RoundedRectangle(cornerRadius: 20, style: .continuous))
                .overlay {
                    RoundedRectangle(cornerRadius: 20, style: .continuous)
                        .strokeBorder(IHColorTokens.accent, lineWidth: isFocused ? 6 : 0)
                }
                .scaleEffect(isFocused && !reduceMotion ? 1.08 : 1.0)
                .shadow(radius: isFocused ? 20 : 0, y: isFocused ? 10 : 0)
                .opacity(configuration.isPressed ? 0.85 : 1.0)
                .animation(reduceMotion ? nil : .easeOut(duration: 0.15), value: isFocused)
        }
    }
}
