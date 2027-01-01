// TabBarSettingsView.swift
// IHFeatures
//
// ELI5: The Settings screen where you choose the buttons along the bottom of your iPhone and their order.
//
// DETAILED: #2580 (plan docs/plans/apple-number-shuffle-tabs.md step 8), D-074 (up to seven, by
// choice), D-246 (the default). Kept on this device under `TabPlan.storageKey`. The choice is put into
// use when this screen is left: changing the bar while it is being edited could move Settings itself
// from a tab to a sheet (or back) and close this screen mid-change.
#if os(iOS)
import SwiftUI

struct TabBarSettingsView: View {
    @AppStorage(TabPlan.storageKey) private var savedTabs = ""
    @Environment(\.scenePhase) private var scenePhase
    @State private var plan = TabPlan()

    var body: some View {
        List {
            Section {
                ForEach(plan.chosen) { section in
                    Label(section.title, systemImage: section.systemImage)
                        .deleteDisabled(section == .home)
                }
                .onMove { from, to in
                    var order = plan.chosen
                    order.move(fromOffsets: from, toOffset: to)
                    plan = TabPlan(chosen: order)
                }
                .onDelete { offsets in
                    for section in offsets.map({ plan.chosen[$0] }) { plan = plan.removing(section) }
                }
            } header: {
                Text("In the Bar")
            } footer: {
                Text("Choose up to seven. An iPhone has room for five buttons: with more than five it shows the first four and puts the rest under More. Home always stays. An iPad or an open iPhone Duo has room for everything, and shows Shuffle only if you choose it.")
            }

            if !plan.available.isEmpty {
                Section {
                    ForEach(plan.available) { section in
                        Button {
                            plan = plan.adding(section)
                        } label: {
                            Label("Add \(section.title)", systemImage: section.systemImage)
                        }
                        .disabled(!plan.canAdd)
                    }
                } header: {
                    Text("Not in the Bar")
                } footer: {
                    if !plan.canAdd { Text("The bar is full. Remove one to add another.") }
                }
            }

            Section {
                Button("Reset to Default") { plan = TabPlan() }
                    .disabled(plan.chosen == TabPlan.standard)
            }
        }
        .environment(\.editMode, .constant(.active))
        .navigationTitle("Tab Bar")
        .onAppear { plan = TabPlan(saved: savedTabs) }
        .onDisappear { savedTabs = plan.saved }
        .onChange(of: scenePhase) { _, phase in if phase == .background { savedTabs = plan.saved } }
    }
}
#endif
