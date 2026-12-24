// TVChurchLogoSettings.swift
// IHFeatures
//
// ELI5: The one Settings switch for the church logo on the TV: "show a faint church logo in the corner while
// following". It is off until someone turns it on, and it is kept on this TV only.
//
// DETAILED (#2338, plan L2): the Logo screen itself always uses the church's logo while following (that is
// what the leader asked the screen to show); only the optional corner mark is a setting. The key is the one
// `TVServiceFollowView` reads.
import SwiftUI

enum TVChurchLogoSettings {
    /// Corner mark on or off, stored on this TV only. Default off.
    static let cornerMarkKey = "app.ihymns.tv.churchLogoCornerMark"
}

/// The Settings row for the corner mark.
struct TVChurchLogoToggleRow: View {
    @AppStorage(TVChurchLogoSettings.cornerMarkKey) private var showsCornerMark = false

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            Toggle("Faint church logo in the corner", isOn: $showsCornerMark)
            Text("While following a service, shows the church's logo very faintly in the top corner, outside the words. The Logo screen always shows it. Needs a church that has a PNG logo.")
                .font(.footnote).foregroundStyle(.secondary)
        }
    }
}
