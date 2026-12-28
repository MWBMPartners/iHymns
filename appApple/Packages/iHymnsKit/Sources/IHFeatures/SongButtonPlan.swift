// SongButtonPlan.swift
// IHFeatures
//
// ELI5: Decides how many song buttons are shown directly. An iPhone keeps four (Aa, Favourite, Add to
// Set List, Show on TV) and puts the rest under "...". A Mac or an iPad has room, so Compare, Share and
// Save for Offline are shown directly as well.
//
// DETAILED: D-104 (#2380), which keeps D-080's four for the iPhone. One plan for every platform, so the
// buttons are the same views in the bar and in the menu (`SongMoreMenu.extraButtons`), never two copies.
import Foundation
#if os(iOS)
import UIKit
#endif

enum SongButtonPlan {
    enum Device: Equatable { case phone, pad, mac, other }

    /// Mac and iPad show more buttons directly; iPhone, Apple TV and Vision keep the four.
    static func showsMoreButtons(on device: Device) -> Bool { device == .pad || device == .mac }

    /// The same, taking the window's width into account: an iPad squeezed into a narrow window
    /// (Slide Over, a thin split) has no more room than an iPhone, so it keeps the four.
    static func showsMoreButtons(on device: Device, isCompactWidth: Bool) -> Bool {
        showsMoreButtons(on: device) && (device == .mac || !isCompactWidth)
    }

    /// True when the "..." menu would hold nothing else (the Mac has no second screen or window items).
    static func menuIsEmptyWhenButtonsShown(on device: Device) -> Bool { device == .mac }

    /// Whether the "..." menu is drawn at all: not on a Mac that already shows every extra in the bar.
    static func showsMoreMenu(on device: Device, extrasInBar: Bool) -> Bool {
        !(extrasInBar && menuIsEmptyWhenButtonsShown(on: device))
    }

    /// S3 (#2403, D-130, D-134): whether the song's buttons sit in the bottom bar. A large iPhone turned sideways is wide
    /// and short, and an open iPhone Duo held tall is wide with a tab bar at the bottom; in both the tab bar covers the
    /// bottom, so the buttons go to the top bar instead.
    static func usesBottomBar(widthIsRegular: Bool, heightIsCompact: Bool, tabBarAtBottom: Bool = false) -> Bool {
        !(widthIsRegular && (heightIsCompact || tabBarAtBottom))
    }

    @MainActor
    static var current: Device {
        #if os(iOS)
        UIDevice.current.userInterfaceIdiom == .pad ? .pad : (UIDevice.current.userInterfaceIdiom == .phone ? .phone : .other)
        #elseif os(macOS)
        .mac
        #else
        .other
        #endif
    }
}
