// IHFoldInfo.swift
// IHDesign
//
// ELI5: Tells a screen whether the phone has a fold (an iPhone Duo), whether the
// fold is "in use" right now (the phone is half-open), and how wide it is, so a
// screen that places things by hand can keep them clear of it. Everywhere else
// (iPad, Mac, normal iPhone, older systems) it says "no fold" and nothing changes.
//
// DETAILED (#2283, plan section 3.3/5): Apple reports the fold as a "division"
// reserved region. It is only active while the phone is half-open; fully open it
// has zero width, and is returned only when asked for with `.includeInactive`, so a
// layout that depends on its existence does not jump as the phone folds. This is
// read in the view's own coordinates through `GeometryProxy.reservedRegions`.
// Apple says the hinge ANGLE is for effects only, so it is deliberately not used here.
// https://developer.apple.com/documentation/swiftui/reservedregion
import SwiftUI

/// What a view knows about the fold in its own area.
///
/// ELI5: "Is there a fold here? Is it active? Where? How wide?"
public struct IHFoldInfo: Sendable, Equatable {
    /// The fold's rectangle, in the reading view's own coordinates. `nil` when the device has no fold.
    public var frame: CGRect?
    /// The phone is half-open right now (the fold is in use).
    public var isActive: Bool

    public init(frame: CGRect? = nil, isActive: Bool = false) {
        self.frame = frame
        self.isActive = isActive
    }

    /// No fold: every device other than iPhone Duo, and every system older than 27.1.
    public static let none = IHFoldInfo()

    /// A fold exists on this device (active or not). Used to keep column counts steady.
    public var hasDivision: Bool { frame != nil }

    /// The fold's width in points; zero when there is none or it is inactive.
    public var width: CGFloat { isActive ? (frame?.width ?? 0) : 0 }
}

extension View {
    /// Keeps `info` up to date with the fold in this view's area.
    ///
    /// ELI5: Put this on a screen, give it somewhere to store the answer, and read the answer.
    /// It draws nothing and does nothing before iOS 27.1.
    public func ihReadFold(into info: Binding<IHFoldInfo>) -> some View {
        background {
            if #available(iOS 27.1, macOS 27.1, tvOS 27.1, watchOS 27.1, visionOS 27.1, *) {
                IHFoldReader(info: info)
            }
        }
    }
}

@available(iOS 27.1, macOS 27.1, tvOS 27.1, watchOS 27.1, visionOS 27.1, *)
private struct IHFoldReader: View {
    @Binding var info: IHFoldInfo

    var body: some View {
        GeometryReader { proxy in
            let regions = proxy.reservedRegions(kind: .division, options: .includeInactive)
            Color.clear
                .onChange(of: regions, initial: true) { _, newValue in
                    let first = newValue.first
                    let updated = IHFoldInfo(frame: first?.frame, isActive: first?.isActive ?? false)
                    if updated != info { info = updated }
                }
        }
        .allowsHitTesting(false)
        .accessibilityHidden(true)
    }
}
