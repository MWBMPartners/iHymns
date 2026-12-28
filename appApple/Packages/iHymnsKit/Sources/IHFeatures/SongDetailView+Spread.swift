// SongDetailView+Spread.swift
// IHFeatures
//
// ELI5: The reading-spread parts of the song screen, kept in their own file so the song screen stays
// under the line budget. On a wide view with the spread switched on, the words are one page and the
// companion (sheet music, translation or details) is the other.
//
// DETAILED (#2283, decision D-022 OD-3 option C): see `SongCompanionView.swift`.
import IHDesign
import IHModels
import SwiftUI

extension SongDetailView {
    /// #2283 — the reading spread. On a wide view with the spread switched on and a companion that
    /// really exists, the words are one page and the companion the other; otherwise one column.
    @ViewBuilder
    var readingLayout: some View {
        if let detail = loadedDetail, isSpread {
            IHAdaptivePair {
                ScrollView { wordsColumn(detail).padding().frame(maxWidth: .infinity, alignment: .leading) }
                    .contentMargins(.bottom, navigationState?.bottomStripHeight ?? 0, for: .scrollContent)
                    .trackReading(offset: $scrollOffset, buttonsHidden: $buttonsHidden)
                    .pinchToResize($textScale, live: $livePinchScale)
            } secondary: {
                SongCompanionView(
                    detail: detail, kinds: companionKinds, translations: otherLanguageCounterparts,
                    related: relatedSongsForCompare, rootViewModel: rootViewModel, chosen: $companionKind
                )
            }
        } else {
            ScrollView {
                content
                    .padding()
                    .frame(maxWidth: horizontalSizeClass == .regular ? 720 : .infinity, alignment: .leading)
                    .frame(maxWidth: .infinity, alignment: .leading)
            }
            // D-120: room at the end for the now-playing strip, so Related Songs can be scrolled clear of it.
            .contentMargins(.bottom, navigationState?.bottomStripHeight ?? 0, for: .scrollContent)
            .trackReading(offset: $scrollOffset, buttonsHidden: $buttonsHidden)
            .pinchToResize($textScale, live: $livePinchScale)
        }
    }

    var loadedDetail: SongDetail? {
        if case .loaded(let detail) = viewModel.loadState { return detail }
        return nil
    }
    var otherLanguageCounterparts: [SongLinkedSong] {
        guard let detail = loadedDetail else { return [] }
        return SongCompanionPlan.otherLanguage(counterpartsForCompare, than: detail.language)
    }
    var companionKinds: [SongCompanionKind] {
        guard let detail = loadedDetail else { return [] }
        return SongCompanionPlan.availableKinds(
            hasSheetMusic: detail.sheetMusicAsset.flatMap { rootViewModel.mediaURL(forStreamPath: $0.streamUrl) } != nil,
            otherLanguageCounterparts: otherLanguageCounterparts.count,
            hasDetailsContent: SongMediaSection.hasAnyMedia(detail) || !detail.works.isEmpty || !relatedSongsForCompare.isEmpty
        )
    }
    var isSpread: Bool {
        guard horizontalSizeClass == .regular, let section = songSideSection, let navigationState else { return false }
        return navigationState.isSpread(in: section) && !companionKinds.isEmpty
    }

    /// The words page of the spread: heading and lyrics only (credits, recordings, works and related
    /// songs are on the companion page).
    func wordsColumn(_ detail: SongDetail) -> some View {
        VStack(alignment: .leading, spacing: 20) {
            SongDetailHeaderView(detail: detail)
            lyricComponents(detail)
            SongCopyrightView(detail: detail)
        }
    }

    @ViewBuilder
    func lyricComponents(_ detail: SongDetail) -> some View {
        let index = LineEnrichmentIndex(detail: detail)
        VStack(alignment: .leading, spacing: 20) {
            ForEach(Array(detail.orderedComponents.enumerated()), id: \.offset) { _, component in
                SongComponentView(
                    component: component,
                    textScale: CGFloat(livePinchScale ?? textScale),
                    showChords: showChords,
                    enrichmentIndex: index,
                    onSelectLine: { lineId in selectedLine = SelectedLine(id: lineId) }
                )
            }
        }
    }

}
