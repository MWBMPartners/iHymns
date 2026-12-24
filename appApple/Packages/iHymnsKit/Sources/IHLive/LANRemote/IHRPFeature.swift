// IHRPFeature.swift
// IHLive/LANRemote
//
// ELI5: A short list of "extras" each end of the remote link can say it
// understands, so a new phone and an old TV (or an old phone and a new TV)
// still get on: anything new is only ever used when the other end has said
// "I know about that".
//
// DETAILED: Apple TV programme T0 (#2332, D-044). The protocol version stays
// `IHRP/1`; bumping it would make the two ends refuse each other outright
// (`IHRPProtocolVersion`). Instead:
//  - the phone's `hello` carries an OPTIONAL `features` list, and the TV's
//    `capabilities` reply carries one too;
//  - a MISSING list means "an older app": send only the messages that existed
//    before this file did (the baseline, `IHRPMessage.requiredFeature == nil`);
//  - every message added AFTER the baseline names the feature it needs in
//    `IHRPMessage.requiredFeature`, and BOTH sending places
//    (`RemoteSessionActor.send`, `TVListenerActor.send`) refuse to send it to
//    an end that has not announced that feature;
//  - only OPTIONAL fields are ever added to existing messages.
// Features travel as plain strings on the wire so an unknown name from a
// newer app is kept, not a decoding failure.
//
// **INVARIANT: a feature name is a capability label. It never carries lyric
// text, a song title, or a token.**
import Foundation

public enum IHRPFeature: String, Sendable, CaseIterable {
    /// The TV reports its current text size multiplier in `state.textScale`.
    case stateTextScale
    /// The TV reports its current backdrop choice (an id such as "default",
    /// never words) in `state.backdrop`.
    case stateBackdrop
    /// The TV reports how many sections the current song has, in
    /// `state.sectionCount`.
    case stateSectionCount
    /// The TV may ask this phone to approve the TV's sign-in (`signInRequest`,
    /// S2 #2334). The message carries only the short code on the TV's screen.
    case signInRequest
}

public enum IHRPFeatures {
    /// Every feature this build understands, as the wire strings.
    public static var announced: [String] { IHRPFeature.allCases.map(\.rawValue) }

    /// `nil` list on the wire means an older app that knows none of them.
    public static func parse(_ raw: [String]?) -> Set<String>? {
        raw.map { Set($0) }
    }

    /// Whether the other end announced `feature`. A missing list is "no".
    public static func peerSupports(_ peer: Set<String>?, _ feature: IHRPFeature) -> Bool {
        peer?.contains(feature.rawValue) ?? false
    }
}
