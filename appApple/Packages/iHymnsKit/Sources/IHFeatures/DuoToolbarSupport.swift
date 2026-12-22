// DuoToolbarSupport.swift
// IHFeatures
//
// ELI5: Small helpers for how toolbars and tab bars behave on an iPhone Duo (#2283). On the
// closed (outer) screen Apple moves bars to a strip down the side of the screen, and that
// strip is short. These helpers say which song buttons must stay visible when it is full
// (text size and chords), which can drop into Apple's "more" menu first (share, save offline),
// and whether a list screen prefers to keep the tab bar or its own buttons. All of it is
// ignored by systems older than iOS 27, so nothing changes there.
//
// DETAILED (plan docs/plans/iphone-duo-2283.md sections 3.2, 8): `visibilityPriority`
// (iOS 27.0) decides which toolbar items fall into the system overflow menu first;
// `toolbarVerticalCompressionBehavior` (iOS 27.1) decides what gives way first in a full side
// strip (HIG: tab bar for navigation-focused screens, toolbar items for task-focused ones);
// `toolbarVerticalBehavior(.disabled)` (iOS 27.1) keeps a one-button sheet's bar horizontal.
// The priority table is a pure function so it can be tested without any UI.
// https://developer.apple.com/documentation/swiftui/toolbaritemvisibilitypriority
import SwiftUI

/// How long a group of song buttons keeps its place on a crowded toolbar.
///
/// ELI5: "Reading controls stay; saving and sharing go into the menu first."
enum SongToolbarPriority: Sendable, Equatable {
    case high, medium, low
}

/// What a list or song screen wants to keep when the side strip is full.
enum IHToolbarCompressionPreference: Sendable {
    /// Keep the screen's own buttons (a song: reading controls matter most).
    case toolbarItems
    /// Keep the tab bar (a list: finding things matters most).
    case tabBar
}

extension View {
    /// Says what gives way first when the side bar strip is full. No effect before iOS 27.1.
    @ViewBuilder
    func ihToolbarPrefers(_ preference: IHToolbarCompressionPreference) -> some View {
        #if os(iOS)
        if #available(iOS 27.1, *) {
            switch preference {
            case .toolbarItems: toolbarVerticalCompressionBehavior(.prefersToolbarItems)
            case .tabBar: toolbarVerticalCompressionBehavior(.prefersTabBar)
            }
        } else {
            self
        }
        #else
        self
        #endif
    }

    /// For a sheet with a single toolbar button: keep its bar horizontal (Apple's suggestion).
    @ViewBuilder
    func ihSingleButtonSheetToolbar() -> some View {
        #if os(iOS)
        if #available(iOS 27.1, *) {
            toolbarVerticalBehavior(.disabled)
        } else {
            self
        }
        #else
        self
        #endif
    }
}

#if os(iOS)
/// A toolbar group that carries a visibility priority on iOS 27 and later, and is a plain group before.
struct PrioritisedToolbarGroup<Content: View>: ToolbarContent {
    let priority: SongToolbarPriority
    let placement: ToolbarItemPlacement
    @ViewBuilder let content: () -> Content

    var body: some ToolbarContent {
        if #available(iOS 27.0, *) {
            switch priority {
            case .high: ToolbarItemGroup(placement: placement, content: content).visibilityPriority(.high)
            case .medium: ToolbarItemGroup(placement: placement, content: content)
            case .low: ToolbarItemGroup(placement: placement, content: content).visibilityPriority(.low)
            }
        } else {
            ToolbarItemGroup(placement: placement, content: content)
        }
    }
}
#endif
