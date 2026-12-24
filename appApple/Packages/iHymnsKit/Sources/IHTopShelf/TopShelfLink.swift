// TopShelfLink.swift
// IHTopShelf
//
// ELI5: The web-style address a banner tile opens: `ihymns://song/MP-1008`. The TV app turns it
// back into "show this song", and checks the viewer may see it before anything goes on screen.
//
// DETAILED: H2 (#2344). A TV app is not handed `https` Universal Links (it has no associated
// domains), so Top Shelf actions use the app's own scheme. `DeepLinkRouter.resolve` (IHAppSupport)
// understands the same shape, so the TV app reads it with the one router. The song id is checked
// here for shape only (letters, digits, dash); the real rule (#27) is applied again by `SongID`.
import Foundation

public enum TopShelfLink {
    public static let scheme = "ihymns"
    public static let songHost = "song"

    public static func url(forSong songId: String) -> URL? {
        guard isPlainSongId(songId) else { return nil }
        var parts = URLComponents()
        parts.scheme = scheme
        parts.host = songHost
        parts.path = "/" + songId
        return parts.url
    }

    static func isPlainSongId(_ value: String) -> Bool {
        guard !value.isEmpty, value.count <= 40 else { return false }
        return value.unicodeScalars.allSatisfy {
            ($0.value >= 48 && $0.value <= 57) || ($0.value >= 65 && $0.value <= 90)
                || ($0.value >= 97 && $0.value <= 122) || $0 == "-"
        }
    }
}
