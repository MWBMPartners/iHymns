// PhoneNumberPadView.swift
// IHFeatures
//
// ELI5: The number pad on the phone remote. Type "237", pick the songbook if you like, tap the
// song, and it goes to the TV. It is the same number pad brain the TV uses.
//
// DETAILED: R2 (#2346), on N1's shared `NumberEntryModel` (#2340). Like the TV view, it never asks
// the server for songs: it searches only the catalogue the phone already holds, which the server
// filtered for this reader (rule #57), so a hidden song and a number that does not exist both give
// "No song with that number here". Keys are at least 56 points square (the minimum is 44), use the
// system's text styles so Dynamic Type works, and carry spoken labels.
import IHModels
import SwiftUI

struct PhoneNumberPadView: View {
    let catalogue: [SongSummary]
    let onSelect: (SongID) -> Void

    @State private var model = NumberEntryModel()
    private let keys: [[Int]] = [[1, 2, 3], [4, 5, 6], [7, 8, 9]]

    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            Picker("Songbook", selection: $model.bookAbbreviation) {
                Text("Any book").tag(String?.none)
                ForEach(NumberEntryModel.books(in: catalogue), id: \.abbreviation) { book in
                    Text(book.name).tag(String?.some(book.abbreviation))
                }
            }

            Text(model.digits.isEmpty ? "Type a number" : model.digits)
                .font(.largeTitle.weight(.bold)).monospacedDigit()
                .frame(maxWidth: .infinity, alignment: .center)
                .accessibilityLabel(model.digits.isEmpty ? "No number typed" : "Number \(model.digits)")

            keypad
            matches
        }
        .padding()
    }

    private var keypad: some View {
        VStack(spacing: 8) {
            ForEach(keys, id: \.self) { row in
                HStack(spacing: 8) { ForEach(row, id: \.self) { digitKey($0) } }
            }
            HStack(spacing: 8) {
                Button { model.deleteLast() } label: { Image(systemName: "delete.left").keyFrame() }
                    .accessibilityLabel("Delete last digit")
                digitKey(0)
                Button { model.clear() } label: { Text("Clear").keyFrame() }
                    .accessibilityLabel("Clear the number")
            }
        }
        .buttonStyle(.bordered)
    }

    private func digitKey(_ digit: Int) -> some View {
        Button { model.append(digit: digit) } label: { Text("\(digit)").font(.title2.weight(.semibold)).keyFrame() }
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

private extension View {
    /// A key at least 56 points square, so it is easy to hit and bigger than the 44 point minimum.
    func keyFrame() -> some View { frame(maxWidth: .infinity, minHeight: 56) }
}
