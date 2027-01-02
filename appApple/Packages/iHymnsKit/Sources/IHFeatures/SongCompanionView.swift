// SongCompanionView.swift
// IHFeatures
//
// ELI5: The second "page" of the reading spread. On a wide screen (an open iPhone Duo, an iPad) the
// words are on one page and this view is the other page: the sheet music, a translation, or the
// song's details (credits, works, related songs, recordings). A small picker chooses which.
//
// DETAILED (#2283, plan docs/plans/iphone-duo-2283.md section 3.3, decision D-022 OD-3 option C):
// "words plus a companion page now, a hymnal-style flow later". The pure `SongCompanionPlan` decides
// which companions a song really has, so an empty page is never shown (a store viewer who may not
// see music gets no sheet-music choice). If nothing is available the spread button is not offered
// and the song stays a single comfortable column.
// https://developer.apple.com/documentation/swiftui/arrangementview
import IHDesign
import IHModels
import SwiftUI

/// The things the second page can show.
enum SongCompanionKind: String, CaseIterable, Identifiable, Sendable {
    case sheetMusic, translation, details
    var id: String { rawValue }
    var title: String {
        switch self {
        case .sheetMusic: "Sheet Music"
        case .translation: "Translation"
        case .details: "Details"
        }
    }
}

/// Which companions exist for a song. Pure, so it can be tested without a screen.
enum SongCompanionPlan {
    static func availableKinds(
        hasSheetMusic: Bool,
        otherLanguageCounterparts: Int,
        hasDetailsContent: Bool
    ) -> [SongCompanionKind] {
        var kinds: [SongCompanionKind] = []
        if hasSheetMusic { kinds.append(.sheetMusic) }
        if otherLanguageCounterparts > 0 { kinds.append(.translation) }
        if hasDetailsContent { kinds.append(.details) }
        return kinds
    }

    /// The counterparts written in another language than the song itself.
    static func otherLanguage(_ counterparts: [SongLinkedSong], than language: String) -> [SongLinkedSong] {
        counterparts.filter { $0.language.lowercased() != language.lowercased() }
    }

    /// The kind to show: the chosen one if it exists, otherwise the first that does.
    static func resolved(_ chosen: SongCompanionKind, in kinds: [SongCompanionKind]) -> SongCompanionKind? {
        kinds.contains(chosen) ? chosen : kinds.first
    }
}

/// The second page of the spread.
struct SongCompanionView: View {
    let detail: SongDetail
    let kinds: [SongCompanionKind]
    let translations: [SongLinkedSong]
    let related: [RelatedSongSummary]
    let rootViewModel: AppRootViewModel
    @Binding var chosen: SongCompanionKind

    var body: some View {
        VStack(spacing: 0) {
            if kinds.count > 1 {
                Picker("Companion page", selection: Binding(get: { SongCompanionPlan.resolved(chosen, in: kinds) ?? chosen }, set: { chosen = $0 })) {
                    ForEach(kinds) { Text($0.title).tag($0) }
                }
                #if !os(watchOS)
                .pickerStyle(.segmented)
                #endif
                .padding()
            }
            page
        }
    }

    @ViewBuilder
    private var page: some View {
        switch SongCompanionPlan.resolved(chosen, in: kinds) {
        case .sheetMusic:
            if let asset = detail.sheetMusicAsset, let url = rootViewModel.mediaURL(forStreamPath: asset.streamUrl) {
                SheetMusicPane(url: url, fetcher: rootViewModel.mediaFetcher)
            }
        case .translation:
            SongCompanionTranslationView(translations: translations, textScale: 1, rootViewModel: rootViewModel)
        case .details:
            ScrollView {
                VStack(alignment: .leading, spacing: 20) {
                    SongMetadataView(detail: detail, rootViewModel: rootViewModel)
                    if SongMediaSection.hasAnyMedia(detail) { SongMediaSection(detail: detail, rootViewModel: rootViewModel) }
                    if !detail.works.isEmpty {
                        SongWorksSection(works: detail.works, currentSongId: detail.songId, rootViewModel: rootViewModel)
                    }
                    if !related.isEmpty {
                        RelatedSongsShelfView(title: "Related Songs", items: related.map(RelatedShelfItem.init(related:)), onCompare: { _ in })
                    }
                }
                .padding()
                .frame(maxWidth: .infinity, alignment: .leading)
            }
            .stripBottomMargin()
        case nil:
            EmptyView()
        }
    }
}

/// A translation or another-language version of the song, read-only beside the words.
private struct SongCompanionTranslationView: View {
    let translations: [SongLinkedSong]
    let textScale: CGFloat
    let rootViewModel: AppRootViewModel
    @State private var pickedId: SongID?

    var body: some View {
        VStack(spacing: 0) {
            if translations.count > 1 {
                Picker("Language", selection: Binding(get: { pickedId ?? translations[0].songId }, set: { pickedId = $0 })) {
                    ForEach(translations) { Text($0.language).tag($0.songId) }
                }
                .padding(.horizontal)
            }
            if let id = pickedId ?? translations.first?.songId {
                SongCompanionLyrics(songId: id, textScale: textScale, rootViewModel: rootViewModel).id(id)
            }
        }
    }
}

/// Loads one song and shows only its title and lyrics (no toolbar, so it never competes with the main song's).
private struct SongCompanionLyrics: View {
    @State private var viewModel: SongDetailViewModel
    let textScale: CGFloat

    init(songId: SongID, textScale: CGFloat, rootViewModel: AppRootViewModel) {
        _viewModel = State(initialValue: SongDetailViewModel(songId: songId, rootViewModel: rootViewModel))
        self.textScale = textScale
    }

    var body: some View {
        ScrollView {
            switch viewModel.loadState {
            case .loaded(let detail):
                VStack(alignment: .leading, spacing: 16) {
                    Text(detail.title).font(.title2.bold())
                    ForEach(Array(detail.orderedComponents.enumerated()), id: \.offset) { _, component in
                        SongComponentView(component: component, textScale: textScale, showChords: false, enrichmentIndex: .empty, onSelectLine: { _ in })
                    }
                }
                .padding()
                .frame(maxWidth: .infinity, alignment: .leading)
            case .error(let message):
                Text(message).foregroundStyle(.secondary).padding()
            default:
                ProgressView().frame(maxWidth: .infinity, minHeight: 120)
            }
        }
        .stripBottomMargin()
        // Read-only on purpose: this song was not opened by the reader, so nothing may record it as viewed.
        .task { await viewModel.loadForReadingOnly() }
    }
}

#if os(iOS)
/// The "Spread" toolbar button: hides the list column so the words and the companion get the whole screen.
struct SongSpreadToolbar: ToolbarContent {
    @Binding var isOn: Bool
    var body: some ToolbarContent {
        PrioritisedToolbarGroup(priority: .low, placement: .secondaryAction) {
            Button {
                isOn.toggle()
            } label: {
                Label(isOn ? "Single Page" : "Spread", systemImage: isOn ? "doc.text" : "book.pages")
            }
        }
    }
}
#endif
