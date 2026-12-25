// IHOpeningSound.swift
// iHymns — IHDesign
//
// Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: plays the soft start-up chime, only if the person turned it on, and never takes over the
// phone's audio from anything else.
//
// DETAILED: D-051. `Audio/startup-sound.m4a` ships inside this package's resource bundle (and so inside
// every app). On iPhone, iPad, Apple TV and Vision the audio session category is `.ambient`: it follows
// the silent switch, mixes with whatever else is playing, and never interrupts it. macOS has no audio
// session, so the sound follows the Mac's own volume and mute. The Apple Watch never plays the sound.
// https://developer.apple.com/documentation/avfaudio/avaudiosession/category/ambient
import AVFoundation
import Foundation

@MainActor
public final class IHOpeningSound {
    private var player: AVAudioPlayer?

    public init() {}

    /// Resource name of the sound inside the package bundle.
    public nonisolated static let resourceName = "startup-sound"

    /// Starts the sound. Does nothing, quietly, if it cannot (no file, no audio).
    public func play() {
        #if os(watchOS)
        return
        #else
        guard let url = Bundle.module.url(forResource: Self.resourceName, withExtension: "m4a", subdirectory: "Audio")
        else { return }
        #if os(iOS) || os(tvOS) || os(visionOS)
        let session = AVAudioSession.sharedInstance()
        try? session.setCategory(.ambient, mode: .default, options: [.mixWithOthers])
        #endif
        guard let player = try? AVAudioPlayer(contentsOf: url) else { return }
        player.volume = 1
        player.prepareToPlay()
        player.play()
        self.player = player
        #endif
    }

    /// Stops the sound (the person skipped the opening).
    public func stop() {
        player?.stop()
        player = nil
    }
}
