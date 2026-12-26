// FavoritesDecoding.swift
// IHAPI
//
// ELI5: Turns the raw bytes `favorites`/`favorites_sync` send back into the
// `[FavoriteEntry]` Swift value the rest of the app uses. Both endpoints
// share the exact same response envelope, so they share this one decoder.
//
// DETAILED: Mirrors `AuthDecoding.swift`'s pattern (a `nonisolated static`
// decode function on `APIClient`, independently unit-testable with zero
// networking). Verified against `api.php`'s `sendJson(['favorites' =>
// $favorites])` in both the `case 'favorites'` and `case 'favorites_sync'`
// handlers (2026-07-07) — both wrap the array in the SAME `{"favorites":
// [...]}` envelope, so `decodeFavorites(from:)` below serves both
// `APIClient.favorites()` and `APIClient.favoritesSync(mode:favorites:)`.
import Foundation
import IHModels

extension APIClient {
    /// Decodes a `favorites` GET or `favorites_sync` POST response body into
    /// `[FavoriteEntry]`.
    ///
    /// - Parameter data: The raw HTTP response body — `{"favorites": [...]}`.
    /// - Throws: `APIError.decoding` on any shape mismatch. NOT lossy (unlike
    ///   `decodeSongsIndex`'s per-row tolerance) — a user's favourites list
    ///   is small (server-capped at 500) and every row's `id` was itself a
    ///   validated `SongID` server-side before being stored, so a decode
    ///   failure here means genuine contract drift, not "one bad row among
    ///   thousands."
    nonisolated public static func decodeFavorites(from data: Data) throws -> [FavoriteEntry] {
        struct Envelope: Decodable {
            let favorites: [FavoriteEntry]
        }
        do {
            return try JSONDecoder().decode(Envelope.self, from: data).favorites
        } catch {
            throw APIError.decoding
        }
    }

    /// Decodes a `favorites_sync` reply together with the two flags that say how much of the request was taken.
    ///
    /// `readOnly` is true when the site answered a plain "merge" without saving anything (saving is paused there);
    /// `truncated` is true when more entries were sent than the site accepts in one request. A missing flag reads as
    /// false.
    nonisolated public static func decodeFavoritesOutcome(from data: Data) throws -> FavoritesSyncOutcome {
        struct Envelope: Decodable {
            let favorites: [FavoriteEntry]
            let readOnly: Bool?
            let truncated: Bool?
        }
        do {
            let envelope = try JSONDecoder().decode(Envelope.self, from: data)
            return FavoritesSyncOutcome(
                favorites: envelope.favorites, readOnly: envelope.readOnly ?? false, truncated: envelope.truncated ?? false
            )
        } catch {
            throw APIError.decoding
        }
    }
}

/// The answer to `favorites_sync`: the account's list, and whether anything was actually saved.
public struct FavoritesSyncOutcome: Sendable, Equatable {
    public let favorites: [FavoriteEntry]
    /// The site answered without saving anything (saving is paused there).
    public let readOnly: Bool
    /// More entries were sent than one request may carry; only the first part was taken.
    public let truncated: Bool

    public init(favorites: [FavoriteEntry], readOnly: Bool = false, truncated: Bool = false) {
        self.favorites = favorites
        self.readOnly = readOnly
        self.truncated = truncated
    }

    /// The most entries one `favorites_sync` request carries.
    public static let requestLimit = 500
}
