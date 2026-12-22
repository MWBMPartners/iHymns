// IHAdaptivePair.swift
// IHDesign
//
// ELI5: Two related views that sit side by side when there is room (an open
// iPhone Duo, an iPad, a Mac) and stack, or show only the main one, when there
// is not (a closed Duo, a normal phone). On an iPhone Duo with iOS 27.1 or
// later, Apple's own two-page container does the work, so nothing important
// lands in the fold. On older systems an ordinary row or column is used and
// people see no change.
//
// DETAILED (#2283, plan docs/plans/iphone-duo-2283.md section 7, D-021/D-022):
// * iOS 27.1+ (and the matching releases on the other platforms):
//   `ArrangementView { primary } secondary: { secondary }` with the `.split`
//   or `.overlay` style. Apple places the two views on the two pages of a
//   half-folded phone by itself.
//   https://developer.apple.com/documentation/swiftui/arrangementview
// * Older systems: an `HStack` / `VStack` chosen by the pure function
//   `IHAdaptivePairRules.fallbackLayout` (testable without any UI).
// * Apple's stated limits, which the guard `tests/test-apple-duo-layout.js`
//   enforces by reading the source: never put an `IHAdaptivePair` inside a
//   `List`, `ScrollView`, `Grid` or `NavigationSplitView` column that lays out
//   other views, and never put a `NavigationSplitView` or `TabView` inside one.
//   Using something Apple says is unsupported can make content unreachable.
// * Never choose a layout from the hinge angle (Apple: the angle is for
//   effects, not layout). Only size, the fold regions and the arrangement view
//   decide, as Apple's guidance says.
import SwiftUI

// MARK: - Pure decisions (unit-tested, no UI)

/// The arrangement an older system (before iOS 27.1) falls back to.
public enum IHAdaptivePairFallback: Sendable, Equatable {
    /// The two views side by side.
    case sideBySide
    /// The first view above the second.
    case stacked
    /// Only the first (main) view. The second is left out.
    case primaryOnly
}

/// Pure layout rules shared by `IHAdaptivePair` and the screens that read the fold.
///
/// ELI5: the small "which layout?" decisions live here as plain functions, so a
/// test can check them without drawing anything.
public enum IHAdaptivePairRules {

    /// Which fallback to use on a system without arrangement views.
    ///
    /// - Parameters:
    ///   - horizontalSizeClass: the screen's width class; `nil` on Mac and Vision, which are wide.
    ///   - allowsHorizontal: the pair may sit side by side.
    ///   - allowsVertical: the pair may stack.
    ///
    /// ELI5: "Wide screen and sideways allowed: side by side. Otherwise stack them if
    /// stacking is allowed, otherwise show only the main view."
    public static func fallbackLayout(
        horizontalSizeClass: UserInterfaceSizeClass?,
        allowsHorizontal: Bool = true,
        allowsVertical: Bool = true
    ) -> IHAdaptivePairFallback {
        let isWide = horizontalSizeClass != .compact
        if isWide && allowsHorizontal { return .sideBySide }
        if allowsVertical { return .stacked }
        return .primaryOnly
    }

    /// How many grid columns to use for a width, keeping the count EVEN when a
    /// fold exists so no tile sits in the fold (Apple, talk 111463).
    ///
    /// - Parameters:
    ///   - availableWidth: width of the grid, in points.
    ///   - minimumColumnWidth: the narrowest a tile may be.
    ///   - spacing: space between tiles.
    ///   - hasDivision: a division (fold) region exists, active or not.
    ///
    /// ELI5: "How many tiles fit across? If the phone can fold in the middle, make it
    /// an even number so the fold falls between two tiles, never through one."
    public static func gridColumnCount(
        availableWidth: CGFloat,
        minimumColumnWidth: CGFloat,
        spacing: CGFloat,
        hasDivision: Bool
    ) -> Int {
        guard availableWidth > 0, minimumColumnWidth > 0 else { return 1 }
        let fitting = Int(((availableWidth + spacing) / (minimumColumnWidth + spacing)).rounded(.down))
        let count = max(1, fitting)
        guard hasDivision, count > 1, count % 2 == 1 else { return count }
        // Odd and a fold exists: take one fewer so the count is even (count is at least 3 here).
        return count - 1
    }

    /// The gap to leave between two columns that must sit on separate pages.
    ///
    /// ELI5: "Never less than the normal gap, and at least as wide as the fold, so the
    /// left column stays on the left page and the right column on the right page."
    public static func gapAvoidingFold(baseGap: CGFloat, foldWidth: CGFloat) -> CGFloat {
        max(baseGap, max(0, foldWidth))
    }
}

// MARK: - The view

/// Two related views that Apple's arrangement view (iOS 27.1+) places side by side,
/// stacked, or over each other, depending on the screen shape and the fold.
///
/// ELI5: Give it a main view and a second view. It decides where each goes.
public struct IHAdaptivePair<Primary: View, Secondary: View>: View {

    /// How the two views relate.
    public enum Style: Sendable, Equatable {
        /// Two parts of equal standing, shown together (list and detail, words and sheet music).
        case split
        /// The second floats over the first (status and controls over words).
        case overlay
    }

    @Environment(\.horizontalSizeClass) private var horizontalSizeClass
    private let style: Style
    private let axes: Axis.Set
    private let primary: Primary
    private let secondary: Secondary

    /// - Parameters:
    ///   - style: `.split` (default) or `.overlay`.
    ///   - axes: which directions the pair may use. `.horizontal` alone means "side by side
    ///     only": a tall screen shows just the main view.
    public init(
        style: Style = .split,
        axes: Axis.Set = [.horizontal, .vertical],
        @ViewBuilder primary: () -> Primary,
        @ViewBuilder secondary: () -> Secondary
    ) {
        self.style = style
        self.axes = axes
        self.primary = primary()
        self.secondary = secondary()
    }

    public var body: some View {
        if #available(iOS 27.1, macOS 27.1, tvOS 27.1, watchOS 27.1, visionOS 27.1, *) {
            arrangement
        } else {
            fallback
        }
    }

    @available(iOS 27.1, macOS 27.1, tvOS 27.1, watchOS 27.1, visionOS 27.1, *)
    @ViewBuilder
    private var arrangement: some View {
        switch style {
        case .split:
            ArrangementView {
                primary
            } secondary: {
                secondary
            }
            .arrangementViewStyle(.split.axes(axes))
        case .overlay:
            ArrangementView {
                primary
            } secondary: {
                secondary
            }
            .arrangementViewStyle(.overlay.axes(axes))
        }
    }

    @ViewBuilder
    private var fallback: some View {
        switch style {
        case .overlay:
            // Before iOS 27.1 there is no floating arrangement, so the second view is a strip that
            // RESERVES its own space at the bottom (a safe-area inset): the words end above it and never
            // sit under it, and it stacks above any bottom bar the app shell adds, not over it.
            primary.safeAreaInset(edge: .bottom, spacing: 0) { secondary }
        case .split:
            switch IHAdaptivePairRules.fallbackLayout(
                horizontalSizeClass: horizontalSizeClass,
                allowsHorizontal: axes.contains(.horizontal),
                allowsVertical: axes.contains(.vertical)
            ) {
            case .sideBySide:
                // The thin line between the two panes: the old set list workbench had one, and a split
                // container on 27.1+ draws its own division.
                HStack(spacing: 0) {
                    primary
                    Divider()
                    secondary
                }
            case .stacked:
                VStack(spacing: 0) {
                    primary
                    Divider()
                    secondary
                }
            case .primaryOnly:
                primary
            }
        }
    }
}
