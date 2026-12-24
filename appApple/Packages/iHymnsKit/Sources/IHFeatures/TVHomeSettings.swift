// TVHomeSettings.swift
// IHFeatures
//
// ELI5: The "This is my own TV" switch. Off by default, so a hall TV never shows one person's reading
// history to the room. On, Home's Continue row also includes the signed-in account's recent songs.
//
// DETAILED: H1 (#2343, D-045). Lane B puts `TVOwnTVToggleRow()` in the Settings screen as one row.
// The switch is stored on this TV only. Signing out turns it off again (`TVHomeViewModel`), so the next
// person starts private.
import SwiftUI

public enum TVHomeSettings {
    public static let ownTVKey = "app.ihymns.tv.isOwnTV"
    public static let footnote = "Off: Continue shows only what was shown on this TV. On: it also shows songs you opened on your other devices."

    public static func isOwnTV(_ defaults: UserDefaults = .standard) -> Bool { defaults.bool(forKey: ownTVKey) }
    public static func setOwnTV(_ on: Bool, _ defaults: UserDefaults = .standard) { defaults.set(on, forKey: ownTVKey) }
}

/// The one Settings row for the switch. Drop it into a `List` or `Form` section.
public struct TVOwnTVToggleRow: View {
    @AppStorage(TVHomeSettings.ownTVKey) private var isOwnTV = false

    public init() {}

    public var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            Toggle("This is my own TV", isOn: $isOwnTV)
            Text(TVHomeSettings.footnote).font(.footnote).foregroundStyle(.secondary)
        }
    }
}
