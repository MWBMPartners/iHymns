// ProjectionChurchBrand.swift
// IHFeatures
//
// ELI5: What the TV may show about the church whose service it is following: its name, and a web address
// for its logo picture. It is worked out from what the server sent, and it is only ever kept while the TV
// is following; leaving the service throws it away.
//
// DETAILED (#2338, plan L2, rule #42): the server offers a root-relative `/org-logo?...` address for a PNG
// only. This type turns it into a full address on the SAME host the app already talks to and refuses
// anything else, so a wrong reply can never make the TV load a picture from another site. The rule for
// which of the two pictures a backdrop uses is here, in pure code: a light backdrop uses the light
// picture or NO picture (the church's name is shown instead), because a logo drawn for a dark ground
// can be invisible on a light page.
import IHDesign
import IHModels
import Foundation

public struct ProjectionChurchBrand: Sendable, Equatable {
    /// The church's name, if the server sent one.
    public let name: String?
    /// The logo for a dark backdrop, a full address on the app's own host.
    public let darkLogoURL: URL?
    /// The logo for a light backdrop, same rules; `nil` when none was offered.
    public let lightLogoURL: URL?

    public init(name: String?, darkLogoURL: URL?, lightLogoURL: URL?) {
        self.name = name
        self.darkLogoURL = darkLogoURL
        self.lightLogoURL = lightLogoURL
    }

    /// Builds the brand from what `service_join` returned, checking every address lands on `base`'s host.
    /// Returns `nil` when there is nothing to show.
    public static func resolve(_ branding: ServiceOrgBranding?, base: URL?) -> ProjectionChurchBrand? {
        guard let branding else { return nil }
        func absolute(_ path: String?) -> URL? {
            guard let path, ServiceOrgLogo.isAcceptable(path: path), let base,
                  let url = URL(string: path, relativeTo: base)?.absoluteURL,
                  url.host == base.host, url.scheme == base.scheme, url.port == base.port,
                  url.path == "/org-logo" else { return nil }
            return url
        }
        let dark = absolute(branding.logo?.path)
        let light = absolute(branding.logo?.lightPath)
        guard branding.name != nil || dark != nil else { return nil }
        return ProjectionChurchBrand(name: branding.name, darkLogoURL: dark, lightLogoURL: light)
    }

    /// The picture to draw on a backdrop: a light page only ever gets the light picture.
    public func logoURL(for backdrop: ProjectionBackdrop) -> URL? {
        backdrop.isLight ? lightLogoURL : darkLogoURL
    }

    /// The words for the Logo screen when there is no picture: the church's name, else "iHymns".
    public var fallbackTitle: String { name ?? "iHymns" }
}
