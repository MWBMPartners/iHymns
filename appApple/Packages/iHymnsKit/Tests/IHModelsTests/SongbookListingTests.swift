// SongbookListingTests.swift
// IHModelsTests
//
// ELI5: Checks the one rule for which songbooks the app may list: a book with no songs the reader
// can see is not listed (#2410, D-122). The server already counts only what this reader may see
// (public-domain-only readers get their own counts), so the rule reads the count it is given.
import Foundation
import Testing
@testable import IHModels

@Suite("SongbookListing (#2410)")
struct SongbookListingTests {

    private static func book(_ id: String, count: Int) throws -> Songbook {
        let json = """
        {"id": "\(id)", "name": "Book \(id)", "songCount": \(count), "colour": null, "isOfficial": true,
         "publisher": null, "publicationYear": null, "copyright": null, "affiliation": null,
         "displayAbbr": null, "language": "en", "websiteUrl": null, "internetArchiveUrl": null,
         "wikipediaUrl": null, "wikidataId": null, "oclcNumber": null, "ocnNumber": null,
         "lcpNumber": null, "isbn": null, "arkId": null, "isniId": null, "viafId": null,
         "lccn": null, "lcClass": null, "parent": null, "series": [], "compilers": [],
         "alternativeNames": [], "links": [], "languages": ["en"]}
        """
        return try JSONDecoder().decode(Songbook.self, from: Data(json.utf8))
    }

    @Test("a book with songs is listed, one with none is not")
    func hidesEmpty() throws {
        let books = [try Self.book("A", count: 3), try Self.book("B", count: 0), try Self.book("C", count: 1)]
        #expect(SongbookListing.listed(books).map(\.id) == ["A", "C"])
    }

    @Test("a count below zero is treated as empty")
    func negativeIsEmpty() throws {
        #expect(SongbookListing.listed([try Self.book("N", count: -1)]).isEmpty)
    }

    @Test("order is kept and an empty list stays empty")
    func keepsOrder() throws {
        let books = [try Self.book("Z", count: 2), try Self.book("A", count: 9)]
        #expect(SongbookListing.listed(books).map(\.id) == ["Z", "A"])
        #expect(SongbookListing.listed([]).isEmpty)
    }

    @Test("a book is only 'known empty' when its count says so")
    func knownEmpty() throws {
        #expect(SongbookListing.isKnownEmpty(try Self.book("E", count: 0)))
        #expect(!SongbookListing.isKnownEmpty(try Self.book("F", count: 4)))
    }
}
