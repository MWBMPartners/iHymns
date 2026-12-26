// AvatarServiceList.swift
// IHFeatures
//
// ELI5: The list of ways a person's round picture can be made: their initials, a photo they upload, or one
// of three outside services. This is the app's copy of the website's list, and a check fails if the two
// ever differ.
//
// DETAILED: #2300 phase A3, rule #61 and rule #35. `userAvatarServices()` in
// `appWeb/public_html/includes/avatar.php` is the ONE list; `js/modules/avatar-services.js` is the browser's
// twin and this file is the Apple twin. `tests/test-apple-profile-screens.js` compares the keys, order,
// outside-service flags, selectable flags, address templates, labels and notes with the PHP list, so a
// service added or reworded on the website fails the build until this file follows. Keep every entry on one
// line in exactly this shape: the check reads it as text.
//
// No choice (nil), an unknown word and the old "none" all mean initials, so nobody contacts an outside
// service unless they picked one.
import Foundation

struct AvatarServiceChoice: Equatable, Identifiable {
    let key: String
    let label: String
    let note: String
    /// True when picking it sends a scrambled form (a hash) of the email address to an outside service.
    let external: Bool
    /// False for the old "none", which is only kept so older saved choices still read.
    let selectable: Bool
    let url: String?

    var id: String { key }
}

enum AvatarServiceList {
    static let all: [AvatarServiceChoice] = [
        .init(key: "initials", label: "Initials", note: "Your initials on a coloured circle. Nothing is sent to anyone.", external: false, selectable: true, url: nil),
        .init(key: "upload", label: "Upload a photo", note: "A picture you choose, kept on this site. It is redrawn as a small square, which removes any location data hidden in it.", external: false, selectable: true, url: nil),
        .init(key: "gravatar", label: "Gravatar", note: "Gravatar is sent a scrambled form of your email address. It sends back the picture you registered with them, or a generated pattern.", external: true, selectable: true, url: "https://www.gravatar.com/avatar/{hash}?s={size}&d=identicon&r=g"),
        .init(key: "libravatar", label: "Libravatar", note: "Libravatar is sent a scrambled form of your email address. It is a community-run service that works like Gravatar.", external: true, selectable: true, url: "https://seccdn.libravatar.org/avatar/{hash}?s={size}&d=identicon&r=g"),
        .init(key: "dicebear", label: "DiceBear pattern", note: "DiceBear is sent a scrambled form of your email address and draws a geometric pattern from it. It has no picture of you.", external: true, selectable: true, url: "https://api.dicebear.com/7.x/identicon/svg?seed={hash}&size={size}"),
        .init(key: "none", label: "None", note: "The same as Initials.", external: false, selectable: false, url: nil),
    ]

    /// What the person is offered.
    static var selectable: [AvatarServiceChoice] { all.filter(\.selectable) }

    /// What a stored choice means today: nothing chosen, an unknown word and the old "none" all mean initials.
    static func effectiveKey(_ stored: String?) -> String {
        let value = (stored ?? "").trimmingCharacters(in: .whitespaces).lowercased()
        if value.isEmpty || value == "none" || !all.contains(where: { $0.key == value }) { return "initials" }
        return value
    }

    static func choice(for stored: String?) -> AvatarServiceChoice {
        let key = effectiveKey(stored)
        return all.first { $0.key == key } ?? all[0]
    }
}
