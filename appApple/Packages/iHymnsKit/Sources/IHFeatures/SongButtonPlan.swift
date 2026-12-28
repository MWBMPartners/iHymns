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

    /// True when the "..." menu would hold nothing else (the Mac has no second screen or window items).
    static func menuIsEmptyWhenButtonsShown(on device: Device) -> Bool { device == .mac }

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
