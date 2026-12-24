// IHRPSignInAudience.swift
// IHLive/LANRemote
//
// ELI5: The two small rules for "TV, ask a phone to approve my sign-in": which phones may be
// asked (only ones this TV already trusts and that understand the request), and what a sign-in
// code must look like before anyone acts on it.
//
// DETAILED: S2 (#2334), plan `docs/plans/apple-tv-programme.md` section S2. Kept PURE (no
// network, no Keychain) so the rules are plain tests (rule #60).
//  - Audience: a connection is asked only when it is PAIRED (a phone that has finished the
//    pairing ceremony; a connection still pairing or never paired is never asked) AND its
//    `hello` announced the `signInRequest` feature (an older phone would drop the connection
//    over an unknown message, so it is simply not asked).
//  - Code: the server's short code is eight letters or digits, shown as `ABCD-EFGH`. A code of
//    any other shape is dropped on both ends before a look-up (it cannot be the TV's code).
// **INVARIANT: the code is a short on-screen code. The long device code, a token and a password
// never reach this file or the message.**
import Foundation

/// Which connections the TV asks.
public enum IHRPSignInAudience {
    public struct Candidate: Sendable, Equatable {
        public let id: UUID
        public let isPaired: Bool
        public let features: Set<String>?
        public init(id: UUID, isPaired: Bool, features: Set<String>?) {
            self.id = id
            self.isPaired = isPaired
            self.features = features
        }
    }

    /// The connections to ask: paired AND announced the feature.
    public static func recipients(among candidates: [Candidate]) -> [UUID] {
        candidates
            .filter { $0.isPaired && IHRPFeatures.peerSupports($0.features, .signInRequest) }
            .map(\.id)
    }
}

/// The shape of the short sign-in code.
public enum IHRPSignInCode {
    /// Eight letters or digits, with an optional single dash in the middle (`ABCD-EFGH`).
    public static func isWellFormed(_ raw: String) -> Bool {
        let scalars = Array(raw.unicodeScalars)
        guard scalars.count == 8 || scalars.count == 9 else { return false }
        for (index, scalar) in scalars.enumerated() {
            if scalars.count == 9, index == 4 {
                if scalar != "-" { return false }
                continue
            }
            guard scalar.isASCII, (scalar.properties.isAlphabetic || ("0"..."9").contains(scalar)) else { return false }
        }
        return true
    }

    /// The code the way the server prints it: upper case with the dash after four characters.
    public static func display(_ raw: String) -> String? {
        guard isWellFormed(raw) else { return nil }
        let clean = raw.replacingOccurrences(of: "-", with: "").uppercased()
        return String(clean.prefix(4)) + "-" + String(clean.suffix(4))
    }
}
