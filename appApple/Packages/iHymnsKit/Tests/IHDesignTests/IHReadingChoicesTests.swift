import Testing
@testable import IHDesign

@Suite("IHReadingChoices")
struct IHReadingChoicesTests {
    @Test("Nothing set means Plain; dyslexia wins over book; the flags round-trip (D-077)")
    func styleChoice() {
        #expect(IHReadingStyleChoice(dyslexia: false, book: false) == .plain)
        #expect(IHReadingStyleChoice(dyslexia: false, book: true) == .book)
        #expect(IHReadingStyleChoice(dyslexia: true, book: true) == .dyslexiaFriendly)
        for choice in IHReadingStyleChoice.allCases {
            let flags = choice.flags
            #expect(IHReadingStyleChoice(dyslexia: flags.dyslexia, book: flags.book) == choice)
        }
        #expect(IHReadingStyleChoice.plain.readingMode == .plain)
        #expect(IHReadingStyleChoice.book.readingMode == .book)
    }

    @Test("Start about 20 points on a phone and 22 on larger screens (#2380)")
    func startingSizes() {
        #expect(IHReadingSize.base(isCompactWidth: true) == 20)
        #expect(IHReadingSize.base(isCompactWidth: false) == 22)
    }

    @Test("Bigger and smaller steps land exactly on 100% when they cross it (review round 2)")
    func stepsReachNormalSize() {
        #expect(IHReadingSize.bigger(0.95) == 1.0)
        #expect(IHReadingSize.smaller(1.05) == 1.0)
        // From the smallest size, three bigger steps reach 100%, and one more goes past it.
        var scale = IHReadingSize.minScale
        var seen: [Double] = []
        for _ in 0..<4 { scale = IHReadingSize.bigger(scale); seen.append(scale) }
        #expect(seen.contains(1.0))
        #expect(seen == [0.85, 0.95, 1.0, 1.1])
        // And back down the same way.
        scale = 1.1
        #expect(IHReadingSize.smaller(scale) == 1.0)
    }

    @Test("Bigger, smaller and pinch stay inside 0.75 to 2.0")
    func scaleLimits() {
        #expect(IHReadingSize.bigger(1.0) == 1.1)
        #expect(IHReadingSize.smaller(1.0) == 0.9)
        #expect(IHReadingSize.bigger(2.0) == 2.0)
        #expect(IHReadingSize.smaller(0.75) == 0.75)
        #expect(IHReadingSize.pinched(from: 1.0, magnification: 1.5) == 1.5)
        #expect(IHReadingSize.pinched(from: 1.5, magnification: 3) == 2.0)
        #expect(IHReadingSize.pinched(from: 1.0, magnification: 0.1) == 0.75)
    }

    @Test("Line spacing: unknown words mean Standard; the extra points grow")
    func lineSpacing() {
        #expect(IHLineSpacing(stored: nil) == .standard)
        #expect(IHLineSpacing(stored: "nonsense") == .standard)
        #expect(IHLineSpacing(stored: "wide") == .wide)
        #expect(IHLineSpacing.standard.extraPoints < IHLineSpacing.roomy.extraPoints)
        #expect(IHLineSpacing.roomy.extraPoints < IHLineSpacing.wide.extraPoints)
    }

    @Test("The shared keys match the registry settings the account keeps")
    func keys() {
        #expect(IHReadingKeys.textScale == "ihLyricsTextScale")
        #expect(IHReadingKeys.showChords == "ihLyricsShowChords")
        #expect(IHReadingKeys.dyslexia == "ihDyslexiaReadingModeEnabled")
    }

    @Test("the slider steps land exactly on 100% and 200%")
    func sliderReaches() {
        let steps = Int(((IHReadingSize.maxScale - IHReadingSize.minScale) / IHReadingSize.sliderStep).rounded())
        let stops = (0...steps).map { IHReadingSize.minScale + Double($0) * IHReadingSize.sliderStep }
        #expect(stops.contains { abs($0 - 1.0) < 0.0001 })
        #expect(stops.contains { abs($0 - 2.0) < 0.0001 })
        #expect(abs(stops.last! - IHReadingSize.maxScale) < 0.0001)
    }
}
