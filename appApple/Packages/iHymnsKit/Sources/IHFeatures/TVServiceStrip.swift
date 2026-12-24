// TVServiceStrip.swift
// IHFeatures
//
// ELI5: The thin line across the top of the Apple TV's Live tab while a service runs:
// "Song 3 of 7 · Next: Abide with Me". If this TV may not show the next title it says "Next: song 4 of 7".
// Below it, for a few seconds, a quiet "Order changed: Next is now ..." when the plan was edited.
//
// DETAILED (#2341, plan F1): pure drawing of an already-prepared `ServiceRunPresentation` (IHModels), which
// holds every word, so the TV and the web cannot drift apart. Text styles only; colours from the design
// tokens; no animation. It is hidden by the caller during a blackout or logo.
import IHDesign
import IHModels
import SwiftUI

struct TVServiceStrip: View {
    let presentation: ServiceRunPresentation
    let orderNotice: String?

    var body: some View {
        VStack(spacing: 12) {
            Text(presentation.stripText)
                .font(.title2.bold())
                .foregroundStyle(.primary)
                .multilineTextAlignment(.center)
                .padding(.horizontal, 32)
                .padding(.vertical, 14)
                .ihGlassCard()
                .accessibilityLabel(presentation.stripText)
            if let orderNotice {
                Text(orderNotice)
                    .font(.title3)
                    .foregroundStyle(.secondary)
                    .padding(.horizontal, 24)
                    .padding(.vertical, 10)
                    .ihGlassCard()
            }
        }
        .padding(.top, 40)
        .accessibilityElement(children: .contain)
    }
}
