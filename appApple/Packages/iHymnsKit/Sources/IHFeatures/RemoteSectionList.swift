// RemoteSectionList.swift
// IHFeatures
//
// ELI5: On the phone remote, the song's sections (Verse 1, Chorus, Verse 2 ...) as a list. Tap one
// and the TV goes there. The words are shown on the phone with the section on the TV marked. The
// phone reads the words from its OWN copy of the song, so nothing about the words crosses the link.
//
// DETAILED: R2 (#2346, plan `docs/plans/apple-tv-programme.md` section R2). Tapping a section sends
// today's `selectSong(songId:componentIndex:lineIndex:)` with the section number; no new message.
// The section number is the position in `SongDetail.orderedComponents`, which is the SAME list the
// TV's `ProjectionSongMap` is built from, so both sides agree even for a repeated chorus or a custom
// order (every entry in the order is its own tappable row). If the TV reports a different number of
// sections (`IHRPState.sectionCount`), or none at all (an older TV), the phone cannot be sure the
// numbers mean the same thing, so the list is hidden and only next and previous stay. The phone's
// copy of the song comes from the account's own permissions (`rootViewModel.songDetail`); a song this
// account may not read gives "Song not available" and no list.
import IHDesign
import IHLive
import IHModels
import SwiftUI

/// The pure rules behind the section list (no view, no network).
struct RemoteSectionPlan: Equatable {
    struct Section: Equatable, Identifiable {
        let index: Int
        let label: String
        let lines: [String]
        var id: Int { index }
    }

    let songId: SongID
    let sections: [Section]

    init(detail: SongDetail) {
        songId = detail.songId
        let ordered = detail.orderedComponents
        var seen: [String: Int] = [:]
        sections = ordered.enumerated().map { index, component in
            var label = Self.baseLabel(for: component, among: ordered)
            seen[label, default: 0] += 1
            if seen[label, default: 0] > 1 { label += " (again)" }
            return Section(index: index, label: label, lines: component.lines)
        }
    }

    /// "Verse 2", or just "Chorus" when the song has only one of that kind.
    static func baseLabel(for component: SongComponent, among all: [SongComponent]) -> String {
        let kind = component.type.isEmpty ? "Section" : component.type.prefix(1).uppercased() + component.type.dropFirst()
        let numbers = Set(all.filter { $0.type == component.type }.map(\.number))
        guard numbers.count > 1, component.number > 0 else { return kind }
        return "\(kind) \(component.number)"
    }

    /// True only when the TV says it has exactly as many sections as this phone's copy. An older TV
    /// that reports nothing, or a different count, hides the list (next and previous still work).
    func matches(tvSectionCount: Int?) -> Bool {
        guard let tvSectionCount else { return false }
        return !sections.isEmpty && tvSectionCount == sections.count
    }

    /// The message that sends the TV to a section: today's `selectSong`, nothing new.
    func intent(forSection index: Int) -> IHRPMessage? {
        guard sections.indices.contains(index) else { return nil }
        return .selectSong(songId: songId, componentIndex: index, lineIndex: nil)
    }

    /// The section the TV is on, if the TV is on this song and the number is in range.
    func currentIndex(in state: IHRPState) -> Int? {
        guard state.songId == songId, let index = state.componentIndex, sections.indices.contains(index) else { return nil }
        return index
    }
}

/// The card on the remote: loads the phone's own copy of the song, then shows the list and the words.
struct RemoteSectionsCard: View {
    let state: IHRPState
    let rootViewModel: AppRootViewModel
    let onIntent: (IHRPMessage) -> Void

    private enum Load: Equatable {
        case none, loading, unavailable
        case ready(RemoteSectionPlan)
    }
    @State private var load: Load = .none
    @State private var showWords = true

    var body: some View {
        Group {
            switch load {
            case .none: EmptyView()
            case .loading:
                ProgressView("Loading the words…").frame(maxWidth: .infinity).ihGlassCard()
            case .unavailable:
                Text(RemoteAppearanceRules.unavailableTitle).foregroundStyle(.secondary)
                    .frame(maxWidth: .infinity, alignment: .leading).ihGlassCard()
            case .ready(let plan):
                card(plan)
            }
        }
        .task(id: state.songId) { await loadSong() }
    }

    @ViewBuilder
    private func card(_ plan: RemoteSectionPlan) -> some View {
        if plan.matches(tvSectionCount: state.sectionCount) {
            VStack(alignment: .leading, spacing: 8) {
                HStack {
                    Text("Sections").font(.headline)
                    Spacer()
                    Toggle("Words", isOn: $showWords).fixedSize()
                }
                let current = plan.currentIndex(in: state)
                ForEach(plan.sections) { section in
                    sectionRow(plan, section, isCurrent: section.index == current)
                }
            }
            .ihGlassCard()
        }
    }

    private func sectionRow(_ plan: RemoteSectionPlan, _ section: RemoteSectionPlan.Section, isCurrent: Bool) -> some View {
        Button {
            if let message = plan.intent(forSection: section.index) { onIntent(message) }
        } label: {
            VStack(alignment: .leading, spacing: 4) {
                HStack {
                    Text(section.label).font(.body.weight(isCurrent ? .bold : .regular))
                    if isCurrent { Image(systemName: "tv").accessibilityHidden(true) }
                    Spacer()
                }
                if showWords {
                    Text(section.lines.joined(separator: "\n")).font(.callout).foregroundStyle(.secondary)
                        .multilineTextAlignment(.leading)
                }
            }
            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            .padding(8)
            .background(isCurrent ? Color.accentColor.opacity(0.15) : Color.clear, in: RoundedRectangle(cornerRadius: 8))
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityLabel("Show \(section.label.lowercased()) on TV")
        .accessibilityValue(isCurrent ? "Showing now" : "")
        .accessibilityAddTraits(isCurrent ? .isSelected : [])
    }

    private func loadSong() async {
        guard let songId = state.songId else { load = .none; return }
        if case .ready(let plan) = load, plan.songId == songId { return }
        load = .loading
        do {
            let detail = try await rootViewModel.songDetail(id: songId)
            guard !Task.isCancelled else { return }
            load = .ready(RemoteSectionPlan(detail: detail))
        } catch {
            guard !Task.isCancelled else { return }
            load = .unavailable
        }
    }
}
