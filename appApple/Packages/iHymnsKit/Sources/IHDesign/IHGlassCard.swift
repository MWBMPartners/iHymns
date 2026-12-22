// IHGlassCard.swift
// IHDesign
//
// ELI5: A reusable "glass panel" background — the frosted, Apple Liquid
// Glass look — that any screen can wrap its content in with one modifier,
// instead of every screen inventing its own glass styling.
//
// DETAILED: Use native glass on each supported platform. visionOS provides
// glassBackgroundEffect; glassEffect is explicitly unavailable there, so a
// compile-time platform branch is required in addition to version checks.
// Older configurations retain the existing solid fallback, never fake glass
// with ultraThinMaterial (strategy §1.4).
// https://developer.apple.com/documentation/swiftui/view/glassbackgroundeffect(in:displaymode:)
// https://developer.apple.com/documentation/swiftui/applying-liquid-glass-to-custom-views
import SwiftUI

/// A `ViewModifier` that wraps its content in the shared iHymns "glass
/// card" treatment.
///
/// ELI5: Put this on any view to give it the frosted-glass card look.
public struct IHGlassCard: ViewModifier {
    /// The corner radius of the glass shape — a single tunable so every
    /// card in the app shares one rounding, rather than each screen picking
    /// its own.
    private let cornerRadius: CGFloat

    public init(cornerRadius: CGFloat = 20) {
        self.cornerRadius = cornerRadius
    }

    public func body(content: Content) -> some View {
        #if os(visionOS)
        content
            .padding()
            .glassBackgroundEffect(in: RoundedRectangle(cornerRadius: cornerRadius))
        #else
        if #available(iOS 26, macOS 26, tvOS 26, watchOS 26, visionOS 26, *) {
            content
                .padding()
                .glassEffect(.regular, in: .rect(cornerRadius: cornerRadius))
        } else {
            // Defensive fallback only — this package's declared platform
            // floor is already OS 26 everywhere, so this branch should be
            // unreachable in practice. It intentionally does NOT fake glass
            // with `.ultraThinMaterial` (strategy §1.4's explicit ban);
            // a plain, honest background is the correct degrade instead.
            content
                .padding()
                .background(Color.primary.opacity(0.06), in: .rect(cornerRadius: cornerRadius))
        }
        #endif
    }
}

public extension View {
    /// Wraps this view in the shared iHymns glass-card treatment.
    ///
    /// ELI5: `.ihGlassCard()` — call this instead of writing your own
    /// glass/background styling.
    func ihGlassCard(cornerRadius: CGFloat = 20) -> some View {
        modifier(IHGlassCard(cornerRadius: cornerRadius))
    }
}
