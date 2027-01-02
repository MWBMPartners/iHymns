// APIClient+Media.swift
// IHAPI
//
// ELI5: Fetches a song's files (sheet music, audio, MIDI, MusicXML) saying who is asking, and
// treats a refusal as an error so it is never saved as if it were the file (#2607, D-261).
import Foundation

/// What one file fetch brought back.
public enum MediaFetchResult: Sendable, Equatable {
    case fetched(data: Data, etag: String?, lastModified: String?)
    /// The server's `304`: the copy already held is current.
    case notModified
}

extension APIClient {
    /// The one way the app reads a song's file. A file on the device is read without a request.
    /// The sign-in and the public-domain header go to the site's own host only, no cookie is sent or
    /// kept, and the answer is refused if the sign-in changed while it was on its way.
    public func fetchMedia(_ url: URL, ifNoneMatch: String? = nil) async throws -> MediaFetchResult {
        if url.isFileURL {
            return .fetched(data: try Data(contentsOf: url), etag: nil, lastModified: nil)
        }
        if isOurSite(url) { await waitUntilSignInKnown() }
        let asker = currentSignIn()
        var request = URLRequest(url: url)
        request.httpShouldHandleCookies = false
        var sent: String?
        if isOurSite(url) {
            if let scope = APIEnvironment.currentContentScopeHeaderValue {
                request.setValue(scope, forHTTPHeaderField: "X-iHymns-Content-Scope")
            }
            if let token = asker.token {
                request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
                sent = token
            }
        }
        if let ifNoneMatch { request.setValue(ifNoneMatch, forHTTPHeaderField: "If-None-Match") }

        let (data, response) = try await session.data(for: request, delegate: Self.redirectCookieGuard)
        guard asker == currentSignIn() else { throw APIError.notSignedIn }
        guard let http = response as? HTTPURLResponse else { throw APIError.server(status: 0, message: nil) }
        noteContentScopeHeader(http, to: request, sentAs: sent)
        if http.statusCode == 304, ifNoneMatch != nil { return .notModified }
        guard (200..<300).contains(http.statusCode) else {
            throw APIError.server(status: http.statusCode, message: nil)
        }
        return .fetched(
            data: data,
            etag: http.value(forHTTPHeaderField: "ETag"),
            lastModified: http.value(forHTTPHeaderField: "Last-Modified")
        )
    }

    /// The sign-in cookie for one audio address, for the player, which streams from a web address
    /// and cannot be given a header. Only for the site's own song files and only when signed in.
    /// It is made in memory and never stored.
    public func mediaCookie(for url: URL) -> HTTPCookie? {
        guard isOurSite(url), url.path.hasPrefix("/song-media/"),
              let token = currentSignIn().token, let host = url.host else { return nil }
        return HTTPCookie(properties: [
            .name: "ihymns_auth", .value: token, .domain: host, .path: "/song-media/", .secure: "TRUE",
        ])
    }

    private func isOurSite(_ url: URL) -> Bool {
        url.scheme == "https" && url.host != nil && url.host == environment.baseURL.host
    }
}
