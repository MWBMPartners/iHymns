// SongSaveProblemAlert.swift
// IHFeatures
//
// ELI5: The small box that says why a song could not be saved on this device.
import SwiftUI

extension View {
    func songSaveProblemAlert(_ viewModel: SongDetailViewModel) -> some View {
        alert("Not Saved", isPresented: Binding(
            get: { viewModel.saveProblem != nil },
            set: { if !$0 { viewModel.saveProblem = nil } }
        )) {
            Button("OK", role: .cancel) {}
        } message: {
            Text(viewModel.saveProblem ?? "")
        }
    }
}
