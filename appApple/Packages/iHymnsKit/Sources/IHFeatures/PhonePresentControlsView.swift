// PhonePresentControlsView.swift
// iHymns (IHFeatures)
//
// ELI5: The phone-side "remote" for the words on a projector, TV or AirPlay screen. A small preview of what
// the big screen shows, plus buttons: show this song, next/previous line or section, blank the screen,
// show the logo, freeze, stop.
//
// DETAILED (#2283 step 13, plan 6.1): a sheet opened from the song toolbar. Everything it does goes through
// `PhonePresenter` / `ProjectionViewModel` (the same intents the Apple TV remote uses), so nothing here
// decides what may be shown: a song the reader may not see is refused by the server (D-017) and the
// presenter says so in `problem`. The preview is the SAME `PhonePresentCanvas` the big screen draws. All
// buttons keep their place on one page of a Duo: this is a single column sheet (plan section 5).
#if os(iOS)
import IHLive
import IHModels
import SwiftUI

struct PhonePresentControlsView: View {
    let presenter: PhonePresenter
    let songId: SongID
    let songTitle: String?
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            List {
                Section { preview.listRowInsets(EdgeInsets()) }
                Section { statusRows }
                if presenter.isOn, presenter.projection.song != nil { Section("Move") { moveRows } }
                if presenter.isOn, presenter.projection.song != nil { Section("Screen") { displayRows } }
            }
            .navigationTitle("Show on Screen")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } } }
            .ihSingleButtonSheetToolbar()
        }
    }

    private var preview: some View {
        PhonePresentCanvas(presenter: presenter)
            .aspectRatio(16.0 / 9.0, contentMode: .fit)
            .clipShape(RoundedRectangle(cornerRadius: 8))
            .accessibilityElement(children: .ignore)
            .accessibilityLabel("Preview of the screen")
            .accessibilityIdentifier("present.preview")
    }

    @ViewBuilder
    private var statusRows: some View {
        Text(statusText).accessibilityIdentifier("present.status")
        if let problem = presenter.problem {
            Label(problem, systemImage: "exclamationmark.triangle").foregroundStyle(.orange)
                .accessibilityIdentifier("present.problem")
        }
        if presenter.isOn, presenter.projection.song != nil, presenter.requestedSongId == songId {
            Button("Stop Showing", role: .destructive) { presenter.stop() }
                .accessibilityIdentifier("present.stop")
        } else {
            Button(presenter.isOn ? "Show This Song" : "Start Showing This Song") {
                Task { await presenter.show(songId: songId) }
            }
            .accessibilityIdentifier("present.show")
        }
    }

    private var statusText: String {
        let name = songTitle.map { "“\($0)”" } ?? "this song"
        if !presenter.isOn { return "Show \(name) on a projector, TV or AirPlay screen. Connect the screen first, then start." }
        switch presenter.isScreenAvailable {
        case .some(true): return "A screen is connected. Words are shown there; this phone stays your remote."
        case .some(false): return "No screen is connected. Connect a projector or choose an AirPlay screen."
        case .none: return "Waiting for a screen. Connect a projector or choose an AirPlay screen."
        }
    }

    @ViewBuilder
    private var moveRows: some View {
        let projection = presenter.projection
        HStack {
            Button { projection.prevComponent() } label: { Label("Previous Section", systemImage: "backward.end") }
            Spacer()
            Button { projection.nextComponent() } label: { Label("Next Section", systemImage: "forward.end") }
        }
        .buttonStyle(.bordered)
        HStack {
            Button { projection.prevLine() } label: { Label("Previous Line", systemImage: "chevron.up") }
            Spacer()
            Button { projection.nextLine() } label: { Label("Next Line", systemImage: "chevron.down") }
        }
        .buttonStyle(.bordered)
    }

    @ViewBuilder
    private var displayRows: some View {
        let projection = presenter.projection
        Picker("Show", selection: Binding(get: { projection.displayState }, set: { projection.setDisplayState($0) })) {
            Text("Words").tag(IHRPDisplayState.lyrics)
            Text("Blank").tag(IHRPDisplayState.blackout)
            Text("Logo").tag(IHRPDisplayState.logo)
            Text("Freeze").tag(IHRPDisplayState.frozen)
        }
        .pickerStyle(.segmented)
        .accessibilityIdentifier("present.display")
    }
}
#endif
