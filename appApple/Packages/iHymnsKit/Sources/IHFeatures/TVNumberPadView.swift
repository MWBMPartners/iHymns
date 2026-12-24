// TVNumberPadView.swift
// IHFeatures
//
// ELI5: The big on-screen number pad on the Project screen. Pick the songbook, press the digits,
// see the song's title, press Show. The keys are in a phone-style grid with Show directly under
// them so the remote does not travel far.
//
// DETAILED: #2340 (D-043 choice 6, plan N1). All the thinking is in `NumberEntryModel`. The songs
// come from `rootViewModel.catalogueLoadState`, the catalogue the server already filtered for this
// reader (rule #57); this view never asks the server for songs itself. When several songs share a
// number (for example the same number in two books) they are all listed to choose from.
import IHDesign
import IHModels
import SwiftUI

struct TVNumberPadView: View {
    let catalogue: [SongSummary]
    var onShow: (SongSummary) -> Void
    var onClose: () -> Void

    @State private var model: NumberEntryModel
    /// X1 (#2349): the Siri Remote starts on key 1 (not on the book chips), so a number can be typed at once.
    private enum FocusTarget: Hashable { case firstKey }
    @FocusState private var focus: FocusTarget?
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning
    private let memory: NumberEntryMemory
    private let palette = IHProjectionPalette.palette(for: .standard)
    private let keys: [[Int]] = [[1, 2, 3], [4, 5, 6], [7, 8, 9]]

    init(catalogue: [SongSummary], memory: NumberEntryMemory = NumberEntryMemory(),
         onShow: @escaping (SongSummary) -> Void, onClose: @escaping () -> Void) {
        self.catalogue = catalogue
        self.memory = memory
        self.onShow = onShow
        self.onClose = onClose
        _model = State(initialValue: NumberEntryModel(bookAbbreviation: memory.lastBook(in: catalogue)))
    }

    var body: some View {
        VStack(alignment: .leading, spacing: 24) {
            Text("Song number").font(.title2.bold()).accessibilityAddTraits(.isHeader)
            bookChoice
            Text(model.digits.isEmpty ? "Type a number" : model.digits)
                .font(.system(.largeTitle, design: .rounded, weight: .bold)).monospacedDigit()
                .accessibilityLabel(model.digits.isEmpty ? "No number typed" : "Number \(model.digits)")
                .accessibilityAddTraits(.updatesFrequently)
            HStack(alignment: .top, spacing: 60) {
                keypad
                matchList
            }
            Button("Close", action: onClose)
        }
        .padding(60)
        .foregroundStyle(palette.lyric.color)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(palette.background.color.opacity(0.96))
        .defaultFocus($focus, .firstKey)
        // Say how many songs match, politely, as digits are typed.
        .onChange(of: matchSummary) { _, text in
            if voiceOverRunning, let text { AccessibilityNotification.Announcement(text).post() }
        }
        #if os(tvOS)
        .onExitCommand(perform: onClose)
        #endif
    }

    private var result: NumberEntryResult { model.result(in: catalogue) }

    /// What is said as the number grows: nothing for an empty number.
    private var matchSummary: String? {
        switch result {
        case .empty: return nil
        case .none: return NumberEntryResult.noneMessage
        case .matches(let songs): return songs.count == 1 ? "1 song matches" : "\(songs.count) songs match"
        }
    }

    private var bookChoice: some View {
        ScrollView(.horizontal) {
            HStack(spacing: 16) {
                bookButton(title: "Any book", abbreviation: nil)
                ForEach(NumberEntryModel.books(in: catalogue), id: \.abbreviation) { book in
                    bookButton(title: book.abbreviation, abbreviation: book.abbreviation)
                }
            }
            .padding(.vertical, 8)
        }
    }

    private func bookButton(title: String, abbreviation: String?) -> some View {
        Button {
            model.bookAbbreviation = abbreviation
            memory.lastBook = abbreviation
        } label: {
            Text(title).fontWeight(model.bookAbbreviation == abbreviation ? .bold : .regular)
        }
        .accessibilityAddTraits(model.bookAbbreviation == abbreviation ? .isSelected : [])
    }

    /// 1-9, then delete / 0 / clear, with Show directly underneath.
    private var keypad: some View {
        VStack(spacing: 16) {
            ForEach(keys, id: \.self) { row in
                HStack(spacing: 16) { ForEach(row, id: \.self) { digitKey($0) } }
            }
            HStack(spacing: 16) {
                Button { model.deleteLast() } label: { Image(systemName: "delete.left").frame(width: 90, height: 60) }
                    .accessibilityLabel("Delete")
                digitKey(0)
                Button { model.clear() } label: { Text("Clear").frame(width: 90, height: 60) }
            }
            Button { showSingleMatch() } label: { Text("Show").font(.title3.bold()).frame(width: 330, height: 60) }
                .disabled(singleMatch == nil)
        }
    }

    @ViewBuilder
    private func digitKey(_ digit: Int) -> some View {
        if digit == 1 {
            digitButton(digit).focused($focus, equals: .firstKey)
        } else {
            digitButton(digit)
        }
    }

    private func digitButton(_ digit: Int) -> some View {
        Button { model.append(digit: digit) } label: {
            Text("\(digit)").font(.title.bold()).frame(width: 90, height: 60)
        }
    }

    @ViewBuilder private var matchList: some View {
        switch result {
        case .empty:
            Text("Press the number of the song").foregroundStyle(palette.caption.color)
        case .none:
            Text(NumberEntryResult.noneMessage)
        case .matches(let songs):
            VStack(alignment: .leading, spacing: 12) {
                if songs.count > 1 { Text("Choose the song").font(.headline) }
                ForEach(songs.prefix(6)) { song in
                    Button { onShow(song) } label: {
                        Text("\(song.songbookAbbreviation) \(song.displayNumber) · \(song.title)").lineLimit(1)
                    }
                }
                if songs.count > 6 { Text("Add more digits or choose a book to narrow this down") }
            }
        }
    }

    private var singleMatch: SongSummary? {
        if case .matches(let songs) = result, songs.count == 1 { return songs[0] }
        return nil
    }

    private func showSingleMatch() {
        if let song = singleMatch { onShow(song) }
    }
}
