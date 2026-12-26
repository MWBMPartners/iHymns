// ProfileScreenSupport.swift
// IHFeatures
//
// ELI5: The two small pieces the profile screens share: the red problem line / green done line, and the
// platform gate they all sit behind.
//
// DETAILED: #2300 phase A3. One place so Edit profile, Change password and Profile picture word and read out
// their results the same way (modularity rule). Typing screens exist on iPhone, iPad, Mac and Vision only
// (plan Part 4); Apple TV signs in by code or phone and Apple Watch shows status, so they get none of this.
#if os(iOS) || os(macOS) || os(visionOS)
import SwiftUI

/// A problem (red) and/or a done message, announced to VoiceOver when they appear.
struct ProfileResultSection: View {
    let problem: String?
    let notice: String?

    var body: some View {
        if problem != nil || notice != nil {
            Section {
                if let problem {
                    Text(problem)
                        .foregroundStyle(.red)
                        .ihProblemLabel(problem)
                }
                if let notice {
                    Text(notice)
                        .accessibilityLabel(notice)
                }
            }
        }
    }
}

extension View {
    /// Gives a sheet a sensible size on the Mac, where an empty `Form` sheet is otherwise tiny.
    func ihProfileSheetSize() -> some View {
        #if os(macOS)
        return frame(minWidth: 420, minHeight: 380)
        #else
        return self
        #endif
    }
}
#endif
