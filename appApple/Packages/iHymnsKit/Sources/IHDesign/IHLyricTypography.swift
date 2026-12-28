// IHLyricTypography.swift
// IHDesign
//
// ELI5: Decides how a line of lyrics should look — mainly, whether it
// should be slanted (italic) because it's a chorus/refrain/bridge line,
// matching how the web site already renders those the exact same way.
//
// DETAILED: Mirrors `.claude/CLAUDE.md` rule #27's closing note — "(Chorus/
// Refrain render italic like Bridge — `.lyric-chorus,.lyric-refrain
// { font-style: italic }`, #1337.)" — verified against the actual CSS in
// `appWeb/public_html/css/app.css`: `.lyric-chorus`/`.lyric-refrain` AND
// `.lyric-bridge`/`.lyric-pre-chorus` all carry `font-style: italic`;
// `.lyric-verse`/`.lyric-intro`/`.lyric-outro` do not. `SongComponent.type`
// (IHModels) is an open `String` (the canonical slugs, confirmed against
// `includes/song_importers.php`'s own vocabulary, include the HYPHENATED
// `"pre-chorus"`, never `"prechorus"`), so this matches on that exact web
// vocabulary rather than introducing a new native-only one.
//
// This is deliberately the FULL extent of "IHDesign — ... LyricTypography
// (chorus/refrain italic per web)" (strategy §1.2) needed for #1399's
// minimal e2e slice ("text-size is enough for now") — the richer
// size-class/platform typography ramp strategy §1.4 describes
// ("watch-glanceable → tvOS projection") is Phase-1 work built on top of
// this same seam.
import SwiftUI

/// Namespace for the shared lyric-line typography rule.
public enum IHLyricTypography {
    /// Component `type` slugs that render italic on the web — everything
    /// else (verse, intro, outro, ...) renders upright.
    private static let italicComponentTypes: Set<String> = ["chorus", "refrain", "bridge", "pre-chorus"]

    /// Whether a component of `type` should render italic, matching the web
    /// CSS rule verbatim. Case-insensitive since `SongComponent.type` is a
    /// free-text `String`, not a validated enum.
    ///
    /// ELI5: "Should this verse/chorus/bridge be slanted?"
    public static func isItalic(componentType: String) -> Bool {
        italicComponentTypes.contains(componentType.lowercased())
    }
}

public extension View {
    /// Applies the shared lyric-reading font, scaled by `textScale`, plus
    /// the conditional chorus/refrain/bridge italic (`IHLyricTypography`) and
    /// the active reading mode (`\.ihReadingMode`, #1412).
    ///
    /// ELI5: `.ihLyricLineStyle(componentType: "chorus")` — draws this text
    /// like a lyric line, slanted if it's a chorus/refrain/bridge line, in
    /// whichever reading style (normal / dyslexia-friendly) is switched on.
    ///
    /// - Parameters:
    ///   - componentType: The owning `SongComponent.type`, e.g. `"verse"`.
    ///   - textScale: A user-controlled size multiplier (#1399's toolbar
    ///     "text-size is enough for now" control) applied on top of the
    ///     base reading size.
    ///
    /// The font/spacing now come from the environment's `IHReadingMode` so a
    /// single injection at `RootContainerView` re-renders EVERY lyric line
    /// on toggle — the call sites (e.g. `SongComponentView`) are unchanged.
    ///   - followsDeviceTextSize: `true` on the screens people read words on (D-027): the size starts at
    ///     20 points (22 on larger screens) and grows with the phone's own text size. `false` (the
    ///     default) keeps the fixed projector sizing the TV screens use.
    func ihLyricLineStyle(componentType: String, textScale: CGFloat = 1.0, followsDeviceTextSize: Bool = false) -> some View {
        modifier(LyricLineStyleModifier(componentType: componentType, textScale: textScale, followsDeviceTextSize: followsDeviceTextSize))
    }
}

/// The `ViewModifier` backing `ihLyricLineStyle` — a struct (not an inline
/// closure) purely so it can read `@Environment(\.ihReadingMode)`, which a
/// plain `View`-extension method cannot. Applies, in order: the
/// chorus/refrain/bridge italic, the reading-mode font, and the reading-mode
/// line/letter spacing (`.standard` spacing is the pre-#1412 look, so the
/// modifier is a verified no-op for users who never enable dyslexia mode).
///
/// DETAILED (#1412 real-italic-face completion): whether a line SHOULD read
/// italic is decided once (`isItalic`) and then applied ONE of two ways
/// depending on `readingMode` — never both, to avoid double-slanting:
///   - plain and book: SwiftUI's synthetic `.italic()` modifier, exactly the
///     pre-existing behaviour (byte-identical — this mode never touches the
///     font-selection path at all).
///   - `.dyslexiaFriendly`: `.italic()` is left OFF, and `isItalic` is
///     threaded into `lyricFont(italic:)` instead, which resolves to the
///     real hand-drawn `OpenDyslexic-Italic` face (`IHReadingMode
///     .dyslexiaItalicFontName`'s doc comment) rather than an algorithmic
///     slant on top of the upright glyphs.
private struct LyricLineStyleModifier: ViewModifier {
    @Environment(\.ihReadingMode) private var readingMode
    @Environment(\.ihLineSpacing) private var lineSpacing
    #if os(iOS)
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass
    #endif
    /// 1 at the default Dynamic Type size, larger or smaller as the person's own text size changes (D-027).
    @ScaledMetric(relativeTo: .body) private var deviceTextSizeFactor: CGFloat = 1
    let componentType: String
    let textScale: CGFloat
    let followsDeviceTextSize: Bool

    private var baseSize: CGFloat {
        guard followsDeviceTextSize else { return IHReadingMode.baseLyricSize }
        #if os(iOS)
        let compact = horizontalSizeClass != .regular
        #else
        let compact = false
        #endif
        return IHReadingSize.base(isCompactWidth: compact) * deviceTextSizeFactor
    }

    func body(content: Content) -> some View {
        let isItalic = IHLyricTypography.isItalic(componentType: componentType)
        content
            .italic(readingMode != .dyslexiaFriendly && isItalic)
            .font(readingMode.lyricFont(baseSize: baseSize, textScale: textScale, italic: isItalic, sizeAlreadyFollowsDeviceTextSize: followsDeviceTextSize))
            .lineSpacing(readingMode.lineSpacing + (followsDeviceTextSize ? lineSpacing.extraPoints : 0))
            .tracking(readingMode.letterTracking)
    }
}
