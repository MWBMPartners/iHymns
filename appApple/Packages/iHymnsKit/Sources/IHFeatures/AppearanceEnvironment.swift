// AppearanceEnvironment.swift
// IHFeatures
//
// ELI5: Hands the app's look (theme, letter style, line spacing) to every screen from one place.
//
// DETAILED: D-077, D-078. The reading choices are read straight from the device's stored values with
// `@AppStorage`, so the "Aa" panel, Settings, and a sign-in that brings a saved choice all re-draw the
// words at once, with no copy held anywhere else. Moved out of `RootContainerView` (which was over
// the line budget) with the theme wiring it replaces: `ihAppearanceEnvironment` (#1412, #1438).
import IHDesign
import SwiftUI

struct AppearanceEnvironment: ViewModifier {
    let theme: IHAppearanceTheme
    @AppStorage(IHReadingKeys.dyslexia) private var dyslexiaReading = false
    @AppStorage(IHReadingKeys.bookStyle) private var bookReadingStyle = false
    @AppStorage(IHReadingKeys.lineSpacing) private var lineSpacingWord = IHLineSpacing.standard.rawValue

    func body(content: Content) -> some View {
        content
            .ihAppearanceEnvironment(
                readingMode: IHReadingStyleChoice(dyslexia: dyslexiaReading, book: bookReadingStyle).readingMode,
                theme: theme
            )
            .environment(\.ihLineSpacing, IHLineSpacing(stored: lineSpacingWord))
    }
}
