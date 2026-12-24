// RemoteSetlistViews.swift
// IHFeatures
//
// ELI5: The "Set list" card on the phone remote: choose one of your set lists, press play, then use
// Next song and Previous song. It shows which place you are at ("3 of 7") and the song names, taken
// from the phone's own song list.
//
// DETAILED: R2 (#2346). The rules live in `RemoteSetlistDriver` (places are positions, rule #51).
// Names come from the catalogue the server filtered for this reader, so a song this account may not
// see shows "Song not available" instead of its title (rule #57). The driver keeps its own copy of the
// order from when play started, and the card says so.
import IHDesign
import IHModels
import SwiftUI

struct RemoteSetlistCard: View {
    let rootViewModel: AppRootViewModel
    @Bindable var driver: RemoteSetlistDriver
    @State private var isChoosing = false

    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            Text("Set list").font(.headline)
            if driver.isActive { playing } else { idle }
        }
        .ihGlassCard()
        .sheet(isPresented: $isChoosing) { chooser }
        .alert(questionTitle, isPresented: questionBinding) { questionButtons } message: { Text(questionMessage) }
    }

    // MARK: Not playing

    private var idle: some View {
        Button { isChoosing = true } label: {
            Label("Play a set list on the TV…", systemImage: "list.bullet.rectangle")
                .frame(maxWidth: .infinity, minHeight: 44)
        }
        .buttonStyle(.bordered)
        .accessibilityHint("Choose one of your set lists and send its songs to the TV one at a time")
    }

    // MARK: Playing

    private var playing: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text(positionText).font(.subheadline).foregroundStyle(.secondary)
            if let current = driver.current {
                Text(title(slot: current)).font(.title3.weight(.semibold))
            }
            if let upcoming = driver.nextSlot {
                Text("Next: \(title(slot: upcoming))").font(.footnote).foregroundStyle(.secondary)
            }
            HStack {
                Button { Task { await driver.previousSong() } } label: {
                    Label("Previous song", systemImage: "backward.end").frame(maxWidth: .infinity, minHeight: 44)
                }
                .disabled(!driver.hasPrevious || driver.isBusy)
                Button { Task { await driver.nextSong() } } label: {
                    Label("Next song", systemImage: "forward.end").frame(maxWidth: .infinity, minHeight: 44)
                }
                .disabled(!driver.hasNext || driver.isBusy)
            }
            .buttonStyle(.borderedProminent)
            Button("Stop playing this set list", role: .destructive) { driver.stop() }
                .frame(minHeight: 44)
            Text("The TV follows the order this set list had when you pressed play.")
                .font(.caption).foregroundStyle(.secondary)
        }
    }

    private var positionText: String {
        let place = (driver.current ?? 0) + 1
        return "\(driver.name) · \(place) of \(driver.slots.count)"
    }

    // MARK: Names (from the phone's own list, never the TV)

    private var catalogue: [SongSummary]? {
        if case .loaded(let songs) = rootViewModel.catalogueLoadState { return songs }
        return nil
    }

    private func title(slot: Int) -> String {
        guard driver.slots.indices.contains(slot) else { return RemoteAppearanceRules.unavailableTitle }
        return RemoteAppearanceRules.displayTitle(for: driver.slots[slot], in: catalogue) ?? "Loading song name…"
    }

    // MARK: Choosing

    private var chooser: some View {
        NavigationStack {
            List {
                if rootViewModel.setlists.filter({ !$0.songs.isEmpty }).isEmpty {
                    Text("You have no set lists with songs yet.").foregroundStyle(.secondary)
                }
                ForEach(rootViewModel.setlists.filter { !$0.songs.isEmpty }) { setlist in
                    Button {
                        isChoosing = false
                        Task { await driver.start(name: setlist.name, songs: setlist.songs.map(\.songId)) }
                    } label: {
                        VStack(alignment: .leading) {
                            Text(setlist.name)
                            Text("\(setlist.songs.count) songs").font(.footnote).foregroundStyle(.secondary)
                        }
                        .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("Play \(setlist.name) on the TV")
                }
            }
            .navigationTitle("Set lists")
            .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Cancel") { isChoosing = false } } }
            .task { await rootViewModel.loadSetlistsIfNeeded(); await rootViewModel.loadCatalogueIfNeeded() }
        }
    }

    // MARK: Questions

    private var questionBinding: Binding<Bool> {
        Binding(get: { driver.question != nil }, set: { if !$0 { driver.dismissQuestion() } })
    }

    private var questionTitle: String {
        switch driver.question {
        case .replace: return "Replace what the TV is showing?"
        case .skip: return "The TV can't show this song"
        case .problem: return "Couldn't reach the TV"
        case nil: return ""
        }
    }

    private var questionMessage: String {
        switch driver.question {
        case .replace: return "Another phone or the TV itself chose the song on screen."
        case .skip(let slot): return "\(title(slot: slot)) may need a sign-in on the TV. Skip it and go on?"
        case .problem: return "Check the TV is on and on the same Wi-Fi, then try again."
        case nil: return ""
        }
    }

    @ViewBuilder private var questionButtons: some View {
        switch driver.question {
        case .replace:
            Button("Replace") { Task { await driver.confirmReplace() } }
            Button("Cancel", role: .cancel) {}
        case .skip:
            Button("Skip it") { Task { await driver.skipUnavailable() } }
            Button("Stay here", role: .cancel) {}
        case .problem, nil:
            Button("OK", role: .cancel) {}
        }
    }
}
