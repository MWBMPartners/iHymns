// ProjectionChurchBrandTests.swift
// IHFeaturesTests
//
// ELI5: The TV only ever loads a church logo from its own server, uses the light picture (or none) on a light
// backdrop, and shows the church's name, else "iHymns", when there is no picture.
import Foundation
import Testing
import IHDesign
import IHModels
@testable import IHFeatures

@Suite("ProjectionChurchBrand (#2338)")
struct ProjectionChurchBrandTests {
    private let base = URL(string: "https://ihymns.app")!

    private func branding(name: String? = "St Mary", dark: String? = "/org-logo?org=12&kind=emblem&variant=dark&v=ab", light: String? = nil) -> ServiceOrgBranding? {
        let logo = dark.map { ServiceOrgLogo(path: $0, lightPath: light) }
        return ServiceOrgBranding(name: name, logo: logo)
    }

    @Test("an address is resolved against the app's own host")
    func resolves() {
        let brand = ProjectionChurchBrand.resolve(branding(light: "/org-logo?org=12&kind=emblem&variant=light&v=cd"), base: base)
        #expect(brand?.darkLogoURL?.absoluteString == "https://ihymns.app/org-logo?org=12&kind=emblem&variant=dark&v=ab")
        #expect(brand?.lightLogoURL?.host == "ihymns.app")
    }

    @Test("no base address, no branding, or an address that is not on our host gives no picture")
    func refuses() {
        #expect(ProjectionChurchBrand.resolve(nil, base: base) == nil)
        #expect(ProjectionChurchBrand.resolve(branding(name: nil), base: nil) == nil)
        // a name still shows without a base
        #expect(ProjectionChurchBrand.resolve(branding(), base: nil)?.darkLogoURL == nil)
        #expect(ProjectionChurchBrand.resolve(branding(), base: nil)?.name == "St Mary")
        #expect(ProjectionChurchBrand.resolve(branding(dark: "https://evil.example/org-logo?org=1"), base: base)?.darkLogoURL == nil)
        #expect(ProjectionChurchBrand.resolve(branding(name: nil, dark: "https://evil.example/org-logo?org=1"), base: base) == nil)
    }

    @Test("a light backdrop never gets the dark picture; dark backdrops get the dark one", arguments: ProjectionBackdrop.allCases)
    func pictureFollowsBackdrop(backdrop: ProjectionBackdrop) {
        let only = ProjectionChurchBrand.resolve(branding(), base: base)
        #expect((only?.logoURL(for: backdrop) != nil) == !backdrop.isLight)
        let both = ProjectionChurchBrand.resolve(branding(light: "/org-logo?org=12&kind=emblem&variant=light&v=cd"), base: base)
        #expect(both?.logoURL(for: backdrop) != nil)
        #expect((both?.logoURL(for: backdrop)?.absoluteString.contains("variant=light") == true) == backdrop.isLight)
    }

    @Test("the Logo screen words: the church's name, else iHymns")
    func fallbackTitle() {
        #expect(ProjectionChurchBrand.resolve(branding(), base: base)?.fallbackTitle == "St Mary")
        #expect(ProjectionChurchBrand.resolve(branding(name: nil), base: base)?.fallbackTitle == "iHymns")
    }
}
