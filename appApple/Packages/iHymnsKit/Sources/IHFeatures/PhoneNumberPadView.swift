// PhoneNumberPadView.swift
// IHFeatures
//
// ELI5: The number pad on the phone remote. Type "237", pick the songbook if you like, tap the
// song, and it goes to the TV. It is the same number pad brain the TV uses.
//
// DETAILED: R2 (#2346), on N1's shared `NumberEntryModel` (#2340). Like the TV view, it never asks
// the server for songs: it searches only the catalogue the phone already holds, which the server
// filtered for this reader (rule #57), so a hidden song and a number that does not exist both give
// "No song with that number here". The number and keys are `NumberKeypad` (#2580), shared with the
// Number screen.
import IHModels
import SwiftUI

struct PhoneNumberPadView: View {
    let catalogue: [SongSummary]
    let onSelect: (SongID) -> Void

    @State private var model = NumberEntryModel()

    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            Picker("Songbook", selection: $model.bookAbbreviation) {
                Text("Any book").tag(String?.none)
                ForEach(NumberEntryModel.books(in: catalogue), id: \.abbreviation) { book in
                    Text(book.name).tag(String?.some(book.abbreviation))
                }
            }

            NumberKeypadDisplay(digits: model.digits)

            NumberKeypad(model: $model) {
                Button { model.clear() } label: { Text("Clear").numberKeyFrame() }
                    .accessibilityLabel("Clear the number")
            }
            matches
        }
        .padding()
    }

    @ViewBuilder
    private var matches: some View {
        switch model.result(in: catalogue) {
        case .empty:
            Text("Type the number of the song").foregroundStyle(.secondary)
        case .none:
            Text(NumberEntryResult.noneMessage).foregroundStyle(.secondary)
        case .matches(let songs):
            VStack(alignment: .leading, spacing: 4) {
                if songs.count > 1 { Text("Choose the song").font(.headline) }
                ForEach(songs.prefix(8)) { song in
                    Button { onSelect(song.songId) } label: {
                        Text("\(song.songbookAbbreviation) \(song.displayNumber) · \(song.title)")
                            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("Show \(song.title) on TV")
                }
                if songs.count > 8 { Text("Add more digits or choose a songbook to narrow this down").font(.footnote) }
            }
        }
    }
}
