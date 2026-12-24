// PhonePresentAccessory.swift
// iHymns (IHFeatures)
//
// ELI5: The bit that tells iOS "when a projector, TV or AirPlay screen is connected, draw the song words on
// it". iOS decides when and where; we only say what to draw. The picture is not touchable.
//
// DETAILED (#2283 step 13, plan 6.1): `sceneAccessory { ExternalNonInteractiveAccessory { ... } }` is iOS 27.0
// and iPhone/iPad only (checked in the iOS 27.3 SDK swiftinterface: macOS, tvOS, watchOS, visionOS are
// unavailable), so it sits behind `#available(iOS 27.0, *)`; on iOS 26 the modifier does nothing and the
// "Show on Screen" control is never offered (`PhonePresenter.isSupportedHere`). The content is the same
// `ProjectionCanvasView` the Apple TV app uses, fed by the presenter's `ProjectionViewModel`, so blackout,
// logo, freeze and the current-line highlight look identical. Only the ACTIVE window of the app registers
// it as enabled (`isActiveWindow`), so two windows never both claim the one outside screen. The accessory is
// enabled only while the reader has switched presenting on, so connecting a screen never shows anything on
// its own. `onAvailabilityChange` feeds `PhonePresenter.isScreenAvailable` for the controls' status line.
import SwiftUI

#if os(iOS)
struct PhonePresentAccessoryModifier: ViewModifier {
    @Bindable var presenter: PhonePresenter
    let isActiveWindow: Bool

    func body(content: Content) -> some View {
        if #available(iOS 27.0, *) {
            content.sceneAccessory {
                ExternalNonInteractiveAccessory(isEnabled: enabledBinding) {
                    PhonePresentCanvas(presenter: presenter)
                }
                .onAvailabilityChange { presenter.setScreenAvailable($0) }
            }
        } else {
            content
        }
    }

    /// On only while the reader wants it AND this is the window they are using.
    private var enabledBinding: Binding<Bool> {
        Binding(
            get: { presenter.isOn && isActiveWindow },
            set: { newValue in if isActiveWindow { presenter.isOn = newValue } }
        )
    }
}

/// What the outside screen draws: the shared projection canvas, read from the presenter.
struct PhonePresentCanvas: View {
    let presenter: PhonePresenter

    var body: some View {
        let content = presenter.projection.renderedContent
        ProjectionCanvasView(
            song: content.song,
            componentIndex: content.position.componentIndex,
            lineIndex: content.position.lineIndex,
            displayState: presenter.projection.displayState,
            isLoading: presenter.projection.isLoadingSong,
            textScale: presenter.projection.textScale,
            style: .phone
        )
    }
}
#endif

extension View {
    /// Registers the outside-screen content for this window (no-op off iPhone/iPad and before iOS 27).
    @ViewBuilder
    func phonePresentAccessory(_ presenter: PhonePresenter?, isActiveWindow: Bool) -> some View {
        #if os(iOS)
        if let presenter { modifier(PhonePresentAccessoryModifier(presenter: presenter, isActiveWindow: isActiveWindow)) } else { self }
        #else
        self
        #endif
    }
}
