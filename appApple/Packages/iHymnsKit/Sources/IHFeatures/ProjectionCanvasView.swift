// ProjectionCanvasView.swift
// IHFeatures
//
// ELI5: The actual full-screen picture on the TV — black background, then
// either nothing (blackout), the "iHymns" logo, or the current
// verse/chorus/bridge, centred, with (maybe) one line standing out (bold and
// brighter, never by colour alone) to show where the congregation should be singing.
// A small caption (book label, number, title) sits in the corner and fades after a
// few seconds. (#2337, plan L1: centred look, 80-point side margins, Reduce Motion,
// high-contrast and colour-blind-safe colour sets, shrink-then-page for long verses.)
//
// DETAILED: #1504 (`.claude/apple-phase2-pr5-spec.md` §5.1). A PURE,
// value-driven `View` — no `ProjectionViewModel` import at all, so it's
// trivially previewable and testable-by-inspection without a fetch/actor
// stack. Every parameter is exactly one of `viewModel.renderedContent`'s
// two fields (`song`/`position`) plus the observed cosmetic properties —
// `ProjectionSceneView` (this same PR) is the one place that reads the
// view-model and hands values in.
//
// Deliberately does NOT reuse `SongComponentView` (Decision D-8): that view
// is a READING screen (long-press enrichment, chords, diff highlighting,
// scroll-list combined-label a11y) — the wrong affordances for a clean
// 10-foot projector surface. This canvas reuses the LOWER shared seams
// instead: `ihLyricLineStyle` (`IHDesign`, the one lyric typography rule),
// `SongDetail.orderedComponents` (the one arrangement-honouring read),
// `IHColorTokens`. Chords/enrichment/diff affordances are deliberately
// ABSENT — mirroring `SongComponentView`'s own "chord symbols are a
// visual-only reading aid... VoiceOver users get the clean lyric text"
// reasoning, taken one step further here: a projector shows clean lyric
// text and nothing else.
import IHDesign
import IHLive
import IHModels
import SwiftUI

/// The full-bleed 10-foot display surface — lyrics, blackout, logo, or a
/// frozen snapshot (frozen-ness is already baked into the values the
/// caller passed in from `renderedContent`; this view has no frozen
/// branch of its own beyond the accessibility label below).
public struct ProjectionCanvasView: View {
    let song: SongDetail?
    let componentIndex: Int?
    let lineIndex: Int?
    let displayState: IHRPDisplayState
    let isLoading: Bool
    let textScale: Double
    let style: ProjectionStyle
    /// Which page of a long section to show (component mode only; line mode follows the sung line).
    let pageIndex: Int
    /// True while the control strip is open: the caption stays up so the number can be read.
    let isCaptionPinned: Bool
    /// Told how many pages the current section needs (1 when it fits).
    let onPageCountChange: (@MainActor (Int) -> Void)?
    /// The church being followed (L2, #2338): its logo fills the Logo screen. `nil` = the plain "iHymns" mark.
    let churchBrand: ProjectionChurchBrand?
    /// A faint church logo in the top corner while words are showing (off unless switched on in Settings).
    let showsCornerMark: Bool

    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @Environment(\.colorSchemeContrast) private var colorSchemeContrast
    @State private var captionVisible = true

    /// 10-foot legibility multiplier layered on top of the body-derived
    /// lyric font size (`ihLyricLineStyle`'s own base) — tune in device
    /// testing; kept as ONE named constant rather than a scattered magic
    /// number (spec §5.1).
    private static let projectionBaseScale: CGFloat = 2.6
    /// tvOS body text is about 29 points; only used to ESTIMATE where pages split (the real size is chosen by the font).
    private static let estimatedBodyPoints: CGFloat = 29

    public init(
        song: SongDetail?, componentIndex: Int?, lineIndex: Int?,
        displayState: IHRPDisplayState, isLoading: Bool, textScale: Double,
        style: ProjectionStyle = .tv, pageIndex: Int = 0, isCaptionPinned: Bool = false,
        onPageCountChange: (@MainActor (Int) -> Void)? = nil,
        churchBrand: ProjectionChurchBrand? = nil, showsCornerMark: Bool = false
    ) {
        self.song = song
        self.componentIndex = componentIndex
        self.lineIndex = lineIndex
        self.displayState = displayState
        self.isLoading = isLoading
        self.textScale = textScale
        self.style = style
        self.pageIndex = pageIndex
        self.isCaptionPinned = isCaptionPinned
        self.onPageCountChange = onPageCountChange
        self.churchBrand = churchBrand
        self.showsCornerMark = showsCornerMark
    }

    private var palette: IHProjectionPalette {
        style.palette(increaseContrast: colorSchemeContrast == .increased)
    }

    public var body: some View {
        let core = ZStack {
            // Black by default (Decision D-6, #2338 lets the phone choose another backdrop); the colour comes from the colour files, never typed here.
            palette.background.color.ignoresSafeArea()
            content
        }
        // Only override the natural accessibility reading when there's
        // something to REPLACE it with (blackout/logo/frozen have nothing
        // — or stale content — worth reading verbatim); the plain `.lyrics`
        // case leaves the component's own `.combine`d label untouched,
        // mirroring `SongComponentView`'s identical "only override when
        // there's something to add" posture.
        if let accessibilityOverride {
            core.accessibilityLabel(accessibilityOverride)
        } else {
            core
        }
    }

    @ViewBuilder
    private var content: some View {
        switch displayState {
        case .blackout:
            EmptyView()
        case .logo:
            logo
        case .lyrics, .frozen:
            lyricsOrPlaceholder
        }
    }

    /// The Logo screen: the followed church's PNG logo when there is one that suits the backdrop, otherwise
    /// the church's name if the server sent it, otherwise "iHymns" (L2, #2338). A failed or slow picture
    /// shows the same words, so the screen is never empty.
    @ViewBuilder
    private var logo: some View {
        if let url = churchBrand?.logoURL(for: style.backdrop) {
            AsyncImage(url: url) { phase in
                if let image = phase.image {
                    image.resizable().scaledToFit()
                        .padding(.horizontal, style.sideMargin).padding(.vertical, style.verticalMargin)
                        .accessibilityHidden(true)
                } else {
                    logoWords
                }
            }
        } else {
            logoWords
        }
    }

    private var logoWords: some View {
        Text(churchBrand?.fallbackTitle ?? "iHymns")
            .font(.system(size: 120, weight: .bold))
            .minimumScaleFactor(0.3)
            .lineLimit(2)
            .multilineTextAlignment(.center)
            .padding(.horizontal, style.sideMargin)
            .foregroundStyle(palette.highlight.color)
    }

    /// The faint corner mark: outside the lyric area (inside the top margin, opposite the caption), tiny and
    /// see-through, never read out, and drawn only once the picture has loaded.
    @ViewBuilder
    private var cornerMark: some View {
        if showsCornerMark, let url = churchBrand?.logoURL(for: style.backdrop) {
            AsyncImage(url: url) { phase in
                if let image = phase.image {
                    image.resizable().scaledToFit().opacity(0.3)
                } else {
                    EmptyView()
                }
            }
            .frame(height: max(style.verticalMargin - 20, 24))
            .padding(.top, 8)
            .padding(.trailing, style.sideMargin)
            .accessibilityHidden(true)
            .allowsHitTesting(false)
        }
    }

    @ViewBuilder
    private var lyricsOrPlaceholder: some View {
        if let song, let componentIndex, song.orderedComponents.indices.contains(componentIndex) {
            GeometryReader { proxy in
                lyrics(song: song, component: song.orderedComponents[componentIndex], size: proxy.size)
            }
        } else if isLoading {
            ProgressView().tint(palette.lyric.color)
        } else {
            Text("No song selected")
                .font(.title)
                .foregroundStyle(palette.caption.color)
        }
    }

    private func lyrics(song: SongDetail, component: SongComponent, size: CGSize) -> some View {
        let areaWidth = max(size.width - style.sideMargin * 2, 1)
        let areaHeight = max(size.height - style.verticalMargin * 2, 1)
        let baseFont = Self.estimatedBodyPoints * Self.projectionBaseScale * CGFloat(textScale)
        let plan = ProjectionPaging.plan(
            lines: component.lines, width: areaWidth, height: areaHeight, baseFont: baseFont,
            minimumScale: style.minimumScale, allowsPaging: style.allowsPaging, extraHeight: 90)
        let page: Int = {
            if let lineIndex { return ProjectionPaging.pageIndex(containing: lineIndex, in: plan.pages) }
            return min(max(pageIndex, 0), max(plan.pages.count - 1, 0))
        }()
        let visible = plan.pages.indices.contains(page) ? plan.pages[page] : 0..<component.lines.count
        let direction: LayoutDirection = ProjectionStyle.isRightToLeft(language: song.language) ? .rightToLeft : .leftToRight

        return VStack(spacing: 20) {
            Text(componentLabel(component, page: page, pageCount: plan.pages.count))
                .font(.title3.smallCaps().bold())
                .foregroundStyle(palette.highlight.color)

            VStack(spacing: 6) {
                ForEach(Array(visible), id: \.self) { index in
                    lineView(component.lines[index], componentType: component.type, isCurrent: lineIndex == index, scale: plan.scale)
                }
            }
            // One accessible unit per component — mirrors
            // `SongComponentView`'s identical `.combine` posture.
            .accessibilityElement(children: .combine)
            // Reduce Motion: no cross-fade between lines, the change is instant.
            .animation(reduceMotion ? nil : .easeInOut(duration: 0.25), value: lineIndex)
        }
        .multilineTextAlignment(.center)
        .environment(\.layoutDirection, direction)
        .padding(.horizontal, style.sideMargin)
        .padding(.vertical, style.verticalMargin)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .center)
        .overlay(alignment: .topLeading) { caption(for: song) }
        .overlay(alignment: .topTrailing) { cornerMark }
        .task(id: captionKey(song)) { await runCaption() }
        .onChange(of: plan.pages.count, initial: true) { _, count in onPageCountChange?(max(count, 1)) }
    }

    // MARK: - Corner caption

    private func captionKey(_ song: SongDetail) -> String { "\(song.songId.rawValue)|\(isCaptionPinned)" }

    /// Shows the caption, holds it a few seconds, then fades it. Runs again on a song change or when
    /// the strip opens or closes (the task id changes), which brings it back.
    private func runCaption() async {
        captionVisible = true
        guard !isCaptionPinned else { return }
        try? await Task.sleep(for: style.captionHold)
        guard !Task.isCancelled else { return }
        withAnimation(reduceMotion ? nil : .easeOut(duration: 0.8)) { captionVisible = false }
    }

    @ViewBuilder
    private func caption(for song: SongDetail) -> some View {
        Text(ProjectionStyle.captionText(number: song.number, songbook: song.songbookAbbreviation, title: song.title))
            .font(.title3)
            .foregroundStyle(palette.caption.color)
            .lineLimit(1)
            .padding(.leading, style.sideMargin)
            .padding(.top, style.verticalMargin / 2)
            .opacity(captionVisible || isCaptionPinned ? 1 : 0)
    }

    /// The section heading on the projector — mirrors `SongComponentView.label`'s
    /// exact rule (that view is a reading view this canvas deliberately doesn't
    /// reuse, Decision D-8; the rule is small enough to mirror directly rather
    /// than extracting a shared helper for one caller on each side).
    ///
    /// ELI5: show the name a curator gave the section, such as "Kyrie", and only
    /// fall back to the automatic "Verse 1" when nobody named it.
    ///
    /// (Corrected 2026-09-14.) When the song page started honouring a curator's
    /// own section name (#1907), this function kept producing "Verse 1" — while
    /// its comment still said it mirrored the song page exactly. An independent
    /// review caught it. Rule #45: a label must be honoured at EVERY place it is
    /// shown, or the feature only half ships — here a congregation would see one
    /// name on their phones and a different one on the screen at the front.
    private func componentLabel(_ component: SongComponent, page: Int, pageCount: Int) -> String {
        let base: String
        if let custom = component.label?.trimmingCharacters(in: .whitespacesAndNewlines), !custom.isEmpty {
            base = custom
        } else {
            base = component.number > 0 ? "\(component.type.capitalized) \(component.number)" : component.type.capitalized
        }
        return pageCount > 1 ? "\(base) · \(page + 1)/\(pageCount)" : base
    }

    /// One lyric line. In line mode the sung line is bold and in the highlight colour while the rest
    /// take the dimmed colour (still 7:1): the difference is weight and brightness, never colour alone.
    @ViewBuilder
    private func lineView(_ line: String, componentType: String, isCurrent: Bool, scale: CGFloat) -> some View {
        let inLineMode = lineIndex != nil
        let sung = inLineMode && isCurrent
        Text(line)
            .ihLyricLineStyle(componentType: componentType, textScale: Self.projectionBaseScale * CGFloat(textScale) * scale)
            .fontWeight(sung ? .heavy : nil)
            .minimumScaleFactor(0.5)
            .lineLimit(nil)
            .foregroundStyle((inLineMode ? (sung ? palette.highlight : palette.dimmedLyric) : palette.lyric).color)
            // A soft glow only when motion is allowed; the bold weight carries the meaning either way.
            .shadow(color: sung && !reduceMotion ? palette.highlight.color.opacity(0.5) : .clear, radius: 12)
    }

    /// "Blackout"/"Logo"/"Frozen" — the three cases spec §5.1 says a
    /// screen-reader user needs told explicitly when lyrics aren't being
    /// read verbatim; `nil` for plain `.lyrics` (nothing to override).
    private var accessibilityOverride: String? {
        switch displayState {
        case .blackout: "Blackout"
        case .logo: "Logo"
        case .frozen: "Frozen"
        case .lyrics: nil
        }
    }
}
