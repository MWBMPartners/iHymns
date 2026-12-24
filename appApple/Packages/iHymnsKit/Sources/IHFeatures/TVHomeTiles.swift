// TVHomeTiles.swift
// IHFeatures
//
// ELI5: What the tiles look like (a song tile, a songbook tile), what a status screen looks like
// (loading / offline), and the list of songs inside a songbook. Everything is big enough to read
// from the sofa and has a spoken label for VoiceOver.
//
// DETAILED: H1 (#2343). Only text styles (never fixed sizes) so the system text-size setting applies.
// Songbook tiles take their colours from `IHSongbookTileStyle` (IHDesign), never from raw numbers here.
import IHDesign
import IHModels
import SwiftUI

struct TVSongTileView: View {
    let tile: TVSongTile

    var body: some View {
        VStack(alignment: .leading, spacing: 10) {
            Text(tile.numberLabel).font(.headline).foregroundStyle(.secondary)
            Text(tile.title).font(.title3.bold()).lineLimit(3).multilineTextAlignment(.leading)
            Spacer(minLength: 0)
            Text(tile.songbookName).font(.callout).foregroundStyle(.secondary).lineLimit(1)
        }
        .padding(24)
        .frame(width: 360, height: 230, alignment: .topLeading)
        .background(.regularMaterial)
        .accessibilityElement(children: .ignore)
    }
}

struct TVBookTileView: View {
    let book: TVBookTile

    var body: some View {
        let style = IHSongbookTileStyle.make(hex: book.colourHex)
        VStack(alignment: .leading, spacing: 8) {
            Text(book.abbreviation).font(.largeTitle.bold()).lineLimit(1).minimumScaleFactor(0.6)
            Spacer(minLength: 0)
            Text(book.name).font(.headline).lineLimit(2).multilineTextAlignment(.leading)
            Text("\(book.songCount) \(book.songCount == 1 ? "song" : "songs")").font(.callout)
        }
        .foregroundStyle(style.foreground)
        .padding(24)
        .frame(width: 300, height: 230, alignment: .topLeading)
        .background(style.background)
        .accessibilityElement(children: .ignore)
    }
}

/// Loading, offline and similar full-screen states. `retry` shows a Retry button.
struct TVHomeStatusView: View {
    let symbol: String
    let title: String
    let detail: String?
    let retry: (() -> Void)?

    var body: some View {
        VStack(spacing: 24) {
            Image(systemName: symbol).font(.largeTitle).accessibilityHidden(true)
            Text(title).font(.title2.bold())
            if let detail { Text(detail).font(.title3).foregroundStyle(.secondary).multilineTextAlignment(.center) }
            if let retry { Button("Retry", action: retry) }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .padding(60)
        .accessibilityElement(children: .combine)
    }
}

/// The songs inside one songbook. Pressing a song shows it on the screen.
struct TVSongbookSongsView: View {
    let book: TVBookTile
    let songs: [TVSongTile]
    let onPick: (SongID) -> Void

    var body: some View {
        List {
            ForEach(songs) { tile in
                Button { onPick(tile.songId) } label: {
                    HStack {
                        Text(tile.number.map(String.init) ?? "–").font(.headline).monospacedDigit().frame(minWidth: 90, alignment: .leading)
                        Text(tile.title).font(.title3)
                    }
                }
                .accessibilityLabel(tile.spokenLabel)
                .accessibilityHint("Shows this song on the screen")
            }
        }
        .navigationTitle(book.name)
    }
}
