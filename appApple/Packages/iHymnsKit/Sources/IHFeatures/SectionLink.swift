// SectionLink.swift
// IHFeatures
//
// ELI5: The one kind of "tap this to open it" link that every list screen uses. Inside the iPhone and iPad
// shell, a tap picks something and the app records the pick (so it is kept when a Duo opens or closes).
// Anywhere else (Mac, Vision, Apple TV, the song side itself) it is the ordinary link it always was.
//
// DETAILED (#2283, plan docs/plans/duo-keep-place-taps-2283.md design A, D-023, modularity rule): the list
// column of a list-and-song split view puts a `SectionListContext` in the environment. With it:
//  * `.row` links (inside `IHSectionList`) are `NavigationLink(value: SectionRoute)` rows of a
//    `List(selection:)`, so the split view highlights the row and shows the song side by itself, and the
//    selection is the app's own record;
//  * `.card` links (Home cards, songbook tiles, shelves: not list rows) are buttons that call
//    `AppNavigationState.show(_:in:)`, which also moves a folded phone to the song side.
// Without the context (the song side, Mac, Vision, TV) they are the typed `NavigationLink(value:)` or
// destination link each screen had before, so those platforms do not change.
// https://developer.apple.com/documentation/swiftui/navigationsplitview
import IHModels
import SwiftUI

/// Present only in the list column of the iPhone and iPad list-and-song split view.
struct SectionListContext {
    let section: RootSection
    let state: AppNavigationState
}

private struct SectionListContextKey: EnvironmentKey {
    static var defaultValue: SectionListContext? { nil }
}

private struct InAdaptiveShellKey: EnvironmentKey {
    static var defaultValue: Bool { false }
}

extension EnvironmentValues {
    var sectionListContext: SectionListContext? {
        get { self[SectionListContextKey.self] }
        set { self[SectionListContextKey.self] = newValue }
    }
    /// True everywhere below the iPhone and iPad tab shell, whose song side registers every destination once.
    var isInAdaptiveShell: Bool {
        get { self[InAdaptiveShellKey.self] }
        set { self[InAdaptiveShellKey.self] = newValue }
    }
}

/// How a link sits in its screen.
enum SectionLinkKind {
    /// A row of a `List` (use inside `IHSectionList`).
    case row
    /// A card, tile or shelf item that is not a list row.
    case card
}

/// A link that opens `route` in the song side, or pushes `legacy` where there is no list-and-song split.
struct IHSectionLink<Legacy: Hashable, Label: View>: View {
    @Environment(\.sectionListContext) private var context
    private let route: SectionRoute
    private let legacy: Legacy
    private let kind: SectionLinkKind
    private let label: Label

    init(_ route: SectionRoute, legacy: Legacy, kind: SectionLinkKind = .card, @ViewBuilder label: () -> Label) {
        self.route = route
        self.legacy = legacy
        self.kind = kind
        self.label = label()
    }

    var body: some View {
        if let context {
            SectionShellLink(route: route, kind: kind, context: context) { label }
        } else {
            NavigationLink(value: legacy) { label }
        }
    }
}

/// Like `IHSectionLink`, for a card that pushes a whole screen (not a value) where there is no split view.
struct IHSectionDestinationLink<Destination: View, Label: View>: View {
    @Environment(\.sectionListContext) private var context
    private let route: SectionRoute
    private let kind: SectionLinkKind
    private let destination: Destination
    private let label: Label

    init(_ route: SectionRoute, kind: SectionLinkKind = .card, @ViewBuilder destination: () -> Destination, @ViewBuilder label: () -> Label) {
        self.route = route
        self.kind = kind
        self.destination = destination()
        self.label = label()
    }

    var body: some View {
        if let context {
            SectionShellLink(route: route, kind: kind, context: context) { label }
        } else {
            NavigationLink { destination } label: { label }
        }
    }
}

private struct SectionShellLink<Label: View>: View {
    let route: SectionRoute
    let kind: SectionLinkKind
    let context: SectionListContext
    @ViewBuilder let label: () -> Label

    var body: some View {
        switch kind {
        case .row:
            NavigationLink(value: route) { label() }
        case .card:
            Button { context.state.show(route, in: context.section) } label: { label() }
        }
    }
}

/// A `List` that, in the shell's list column, is bound to the section's selection so the split view
/// highlights the picked row. Anywhere else it is an ordinary list.
struct IHSectionList<Data: RandomAccessCollection, Row: View>: View where Data.Element: Identifiable {
    @Environment(\.sectionListContext) private var context
    private let data: Data
    private let row: (Data.Element) -> Row

    init(_ data: Data, @ViewBuilder row: @escaping (Data.Element) -> Row) {
        self.data = data
        self.row = row
    }

    var body: some View {
        #if os(iOS)
        if let context {
            List(data, selection: context.state.selectionBinding(for: context.section), rowContent: row)
        } else {
            List(data, rowContent: row)
        }
        #else
        List(data, rowContent: row)
        #endif
    }
}

// MARK: - Destinations a screen registers only when it is not inside the shell

/// Registers a typed destination only outside the iPhone and iPad shell. Inside it, the song side registers
/// each destination ONCE (`ihSectionDestinations`); a second copy in the list column would, on a closed
/// phone where both columns share one stack, trigger SwiftUI's "declared earlier on the stack" warning.
private struct StandaloneDestination<Value: Hashable, Destination: View>: ViewModifier {
    @Environment(\.isInAdaptiveShell) private var inShell
    let destination: (Value) -> Destination

    func body(content: Content) -> some View {
        if inShell {
            content
        } else {
            content.navigationDestination(for: Value.self, destination: destination)
        }
    }
}

extension View {
    /// A sheet is its own little screen: it must not inherit "I am inside the iPhone and iPad shell", the list
    /// column's link context or the song side's section from the screen that opened it, or a link inside the
    /// sheet would change the section underneath it and a destination it needs would never be registered.
    /// Apply it to the content of every `.sheet` that can hold song links (#2283 review).
    func ihSheetScope() -> some View {
        environment(\.isInAdaptiveShell, false)
            .environment(\.sectionListContext, nil)
            .environment(\.songSideSection, nil)
    }

    func ihStandaloneDestination<Value: Hashable, Destination: View>(
        for type: Value.Type,
        @ViewBuilder destination: @escaping (Value) -> Destination
    ) -> some View {
        modifier(StandaloneDestination(destination: destination))
    }
}
