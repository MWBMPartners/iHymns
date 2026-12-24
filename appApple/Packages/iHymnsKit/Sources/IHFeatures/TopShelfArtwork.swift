// TopShelfArtwork.swift
// IHFeatures
//
// ELI5: Draws the picture for one banner tile: the songbook's own colour, the book and number, the
// song's title, and a small "iHymns" mark. No photographs, only colours and words.
//
// DETAILED: H2 (#2344). Colours come from `IHSongbookTileStyle` (the same function the Home songbook tiles
// use), so a tile looks like its book. Rendered once by the app (`ImageRenderer`) and saved into the
// shared folder; the banner extension only loads the file. A 16:9 picture at twice the usual size.
import IHDesign
import ImageIO
import SwiftUI

enum TopShelfArtwork {
    static let size = CGSize(width: 1216, height: 684)

    @MainActor
    static func png(for tile: TVSongTile, book: TVBookTile?) -> Data? {
        let renderer = ImageRenderer(content: TopShelfTileArt(tile: tile, colourHex: book?.colourHex))
        renderer.scale = 1
        renderer.proposedSize = ProposedViewSize(size)
        guard let image = renderer.cgImage else { return nil }
        let data = NSMutableData()
        guard let target = CGImageDestinationCreateWithData(data, "public.png" as CFString, 1, nil) else { return nil }
        CGImageDestinationAddImage(target, image, nil)
        return CGImageDestinationFinalize(target) ? data as Data : nil
    }
}

struct TopShelfTileArt: View {
    let tile: TVSongTile
    let colourHex: String?

    var body: some View {
        let style = IHSongbookTileStyle.make(hex: colourHex)
        VStack(alignment: .leading, spacing: 24) {
            Text(tile.numberLabel).font(.title2.weight(.semibold))
            Text(tile.title).font(.largeTitle.bold()).lineLimit(3).minimumScaleFactor(0.5)
            Spacer(minLength: 0)
            Text("iHymns").font(.title3.weight(.medium)).opacity(0.8)
        }
        .foregroundStyle(style.foreground)
        .padding(72)
        .frame(width: TopShelfArtwork.size.width, height: TopShelfArtwork.size.height, alignment: .topLeading)
        .background(style.background)
    }
}
