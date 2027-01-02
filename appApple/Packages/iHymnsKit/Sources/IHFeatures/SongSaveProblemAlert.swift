// SongSaveProblemAlert.swift
// IHFeatures
//
// ELI5: The small box that says why a song could not be saved on this device.
import SwiftUI

extension View {
    func songSaveProblemAlert(_ viewModel: SongDetailViewModel) -> some View {
        let title = viewModel.saveProblem == AppRootViewModel.filesNotSavedInServiceMessage ? "Files Not Saved" : "Not Saved"
        return alert(title, isPresented: Binding(
            get: { viewModel.saveProblem != nil },
            set: { if !$0 { viewModel.saveProblem = nil } }
        )) {
            Button("OK", role: .cancel) {}
        } message: {
            Text(viewModel.saveProblem ?? "")
        }
    }
}
