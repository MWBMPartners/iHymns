// AvatarPhotoPreparer.swift
// IHFeatures
//
// ELI5: Gets a chosen picture ready to send: checks it really is a picture the site accepts (JPEG, PNG or
// WebP, up to 5 MB) and, when it is some other kind (a phone's HEIC photo, say) or too big, makes a smaller
// JPEG copy of it first.
//
// DETAILED: #2300 phase A3, mirrors `userAvatarPhotoProcess()` in `includes/avatar.php` and the web picker
// (`js/modules/avatar-crop.js`). The server still checks everything and redraws the picture as a 512 pixel
// square, so this only saves a trip and handles formats the server refuses. Pure functions over `Data` and
// ImageIO (no screens, no permissions, no Keychain); the picture a person chooses through the system picker
// arrives as bytes, so the app asks for no photo-library permission at all.
import Foundation
import ImageIO
import UniformTypeIdentifiers

enum AvatarPhotoPreparer {
    /// The largest upload the server takes (5 MB).
    static let maxBytes = 5 * 1024 * 1024
    /// A copy made here is no longer than this on its longest side (the server redraws to 512 anyway).
    static let maxSide = 2048

    struct Prepared: Equatable {
        let data: Data
        let mimeType: String
    }

    enum Failure: Error, Equatable {
        /// Nothing was chosen, or the file was empty.
        case empty
        /// It is not a picture the app can read (or it is an SVG, which is never accepted).
        case notAPicture
        /// Even after shrinking it is over 5 MB.
        case tooLarge
    }

    /// The type the server accepts, from the first bytes of the file, or nil when it is none of them.
    static func acceptedMimeType(of data: Data) -> String? {
        let b = [UInt8](data.prefix(12))
        if b.count >= 3, b[0] == 0xFF, b[1] == 0xD8, b[2] == 0xFF { return "image/jpeg" }
        if b.count >= 8, b[0] == 0x89, b[1] == 0x50, b[2] == 0x4E, b[3] == 0x47, b[4] == 0x0D, b[5] == 0x0A, b[6] == 0x1A, b[7] == 0x0A { return "image/png" }
        if b.count >= 12, b[0...3] == [0x52, 0x49, 0x46, 0x46], b[8...11] == [0x57, 0x45, 0x42, 0x50] { return "image/webp" }
        return nil
    }

    static func prepare(_ data: Data) -> Result<Prepared, Failure> {
        guard !data.isEmpty else { return .failure(.empty) }
        if looksLikeSVG(data) { return .failure(.notAPicture) }
        if let mime = acceptedMimeType(of: data), data.count <= maxBytes {
            return .success(Prepared(data: data, mimeType: mime))
        }
        guard let copy = transcodeToJPEG(data) else {
            // An accepted type we could not re-read is still too big to send as it is.
            return .failure(acceptedMimeType(of: data) != nil ? .tooLarge : .notAPicture)
        }
        return copy.count <= maxBytes ? .success(Prepared(data: copy, mimeType: "image/jpeg")) : .failure(.tooLarge)
    }

    private static func looksLikeSVG(_ data: Data) -> Bool {
        let head = String(decoding: data.prefix(512), as: UTF8.self).lowercased()
        return head.contains("<svg") || (head.hasPrefix("<?xml") && head.contains("svg"))
    }

    /// A smaller JPEG copy (metadata such as location is not carried over).
    private static func transcodeToJPEG(_ data: Data) -> Data? {
        guard let source = CGImageSourceCreateWithData(data as CFData, nil), CGImageSourceGetCount(source) > 0 else { return nil }
        let options: [CFString: Any] = [
            kCGImageSourceCreateThumbnailFromImageAlways: true,
            kCGImageSourceCreateThumbnailWithTransform: true,
            kCGImageSourceThumbnailMaxPixelSize: maxSide,
        ]
        guard let image = CGImageSourceCreateThumbnailAtIndex(source, 0, options as CFDictionary) else { return nil }
        let out = NSMutableData()
        guard let destination = CGImageDestinationCreateWithData(out, UTType.jpeg.identifier as CFString, 1, nil) else { return nil }
        CGImageDestinationAddImage(destination, image, [kCGImageDestinationLossyCompressionQuality: 0.85] as CFDictionary)
        return CGImageDestinationFinalize(destination) ? out as Data : nil
    }
}
