// AppRootViewModel+LoadedCatalogue.swift
// IHFeatures
//
// ELI5: "The songs this reader is allowed to see", exactly as the app already holds them.
//
// DETAILED: #2340. The catalogue is loaded from the server with the public-domain scope rule
// applied for this reader (rule #57), so what is in it is already filtered. The TV number pad
// searches only inside this list and never asks the server for songs by itself. Empty until the
// catalogue has loaded.
import IHModels

extension AppRootViewModel {
    public var loadedCatalogue: [SongSummary] {
        if case .loaded(let songs) = catalogueLoadState { return songs }
        return []
    }
}
