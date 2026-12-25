// AccountModels.swift
// IHModels
//
// ELI5: The shapes of the answers the account calls give back: my signed-in
// devices, my song requests, my deleted set lists, a public profile and so on.
//
// DETAILED: #2300 phase A1. Modelled from `api-docs.yaml` and the live
// `api.php` cases (read 2026-12-25). Every field the server may leave out is
// optional, and every word list (a request's status, a deleted list's reason)
// keeps an `unknown` case, so a newer server never breaks an older app
// (plan Part 4, risks). No screens use these yet; A2 to A7 do.
import Foundation

// MARK: - Deleting the account

/// When an account deletion should happen.
public enum AccountDeleteWhen: String, Sendable, Equatable {
    /// Erase now. The server treats a missing `when` the same way.
    case now
    /// Keep the account for 30 days; signing in again before the date cancels it.
    case grace
}

/// What `account_delete` answered with.
public struct AccountDeletionResult: Sendable, Equatable, Decodable {
    /// True when the account was erased now.
    public let deleted: Bool
    /// True when a 30-day deletion was scheduled.
    public let scheduled: Bool
    /// The UTC time the account will be erased, when `scheduled`.
    public let deletionDueAt: String?

    public init(deleted: Bool, scheduled: Bool, deletionDueAt: String? = nil) {
        self.deleted = deleted
        self.scheduled = scheduled
        self.deletionDueAt = deletionDueAt
    }

    private enum CodingKeys: String, CodingKey { case deleted, scheduled, deletionDueAt }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        deleted = try c.decodeIfPresent(Bool.self, forKey: .deleted) ?? false
        scheduled = try c.decodeIfPresent(Bool.self, forKey: .scheduled) ?? false
        deletionDueAt = try c.decodeIfPresent(String.self, forKey: .deletionDueAt)
    }
}

// MARK: - Devices

/// One signed-in device from `devices_list`.
public struct SignedInDevice: Sendable, Equatable, Identifiable, Decodable {
    /// The short device id to pass to `device_signout` and `device_rename` (never the sign-in token).
    public let id: String
    public let deviceName: String?
    public let platform: String?
    public let appVersion: String?
    public let lastSeenAt: String?
    public let createdAt: String?
    public let expiresAt: String?
    /// True for the sign-in that made this very request.
    public let isCurrent: Bool
    public let issuedVia: String?
    /// True when the sign-in belongs to one device (the app sent an install id).
    public let boundToDevice: Bool

    public init(
        id: String, deviceName: String? = nil, platform: String? = nil, appVersion: String? = nil,
        lastSeenAt: String? = nil, createdAt: String? = nil, expiresAt: String? = nil,
        isCurrent: Bool = false, issuedVia: String? = nil, boundToDevice: Bool = false
    ) {
        self.id = id
        self.deviceName = deviceName
        self.platform = platform
        self.appVersion = appVersion
        self.lastSeenAt = lastSeenAt
        self.createdAt = createdAt
        self.expiresAt = expiresAt
        self.isCurrent = isCurrent
        self.issuedVia = issuedVia
        self.boundToDevice = boundToDevice
    }

    private enum CodingKeys: String, CodingKey {
        case id, deviceName, platform, appVersion, lastSeenAt, createdAt, expiresAt, isCurrent, issuedVia, boundToDevice
    }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(String.self, forKey: .id)
        deviceName = try c.decodeIfPresent(String.self, forKey: .deviceName)
        platform = try c.decodeIfPresent(String.self, forKey: .platform)
        appVersion = try c.decodeIfPresent(String.self, forKey: .appVersion)
        lastSeenAt = try c.decodeIfPresent(String.self, forKey: .lastSeenAt)
        createdAt = try c.decodeIfPresent(String.self, forKey: .createdAt)
        expiresAt = try c.decodeIfPresent(String.self, forKey: .expiresAt)
        isCurrent = try c.decodeIfPresent(Bool.self, forKey: .isCurrent) ?? false
        issuedVia = try c.decodeIfPresent(String.self, forKey: .issuedVia)
        boundToDevice = try c.decodeIfPresent(Bool.self, forKey: .boundToDevice) ?? false
    }
}

/// One automatic sign-in key, as the list shows it: the platform and dates only, never the key.
public struct EnrolKeySummary: Sendable, Equatable, Decodable {
    public let platform: String
    public let createdAt: String?
    public let lastUsedAt: String?
    public let expiresAt: String?

    public init(platform: String, createdAt: String? = nil, lastUsedAt: String? = nil, expiresAt: String? = nil) {
        self.platform = platform
        self.createdAt = createdAt
        self.lastUsedAt = lastUsedAt
        self.expiresAt = expiresAt
    }
}

/// The whole `devices_list` answer.
public struct DevicesList: Sendable, Equatable {
    public let devices: [SignedInDevice]
    public let enrolKeys: [EnrolKeySummary]

    public init(devices: [SignedInDevice], enrolKeys: [EnrolKeySummary] = []) {
        self.devices = devices
        self.enrolKeys = enrolKeys
    }
}

// MARK: - My song requests

/// Where a song request stands. A word the app does not know reads as `unknown`.
public enum SongRequestStatus: Sendable, Equatable {
    case pending, reviewed, added, declined
    case unknown(String)

    public init(word: String) {
        switch word {
        case "pending": self = .pending
        case "reviewed": self = .reviewed
        case "added": self = .added
        case "declined": self = .declined
        default: self = .unknown(word)
        }
    }
}

/// One of my own song requests, from `my_song_requests`.
public struct MySongRequest: Sendable, Equatable, Identifiable, Decodable {
    public let id: Int
    public let title: String
    public let songbook: String?
    public let songNumber: String?
    public let language: String?
    public let details: String?
    public let status: SongRequestStatus
    /// The song's id, only when this person may open it.
    public let resolvedSongId: String?
    public let canOpenSong: Bool
    /// The curators' message to this person.
    public let messageToRequester: String?
    /// True until the person opens the update.
    public let updated: Bool
    public let notifyRequester: Bool
    public let createdAt: String?
    public let updatedAt: String?

    public init(
        id: Int, title: String, songbook: String? = nil, songNumber: String? = nil, language: String? = nil,
        details: String? = nil, status: SongRequestStatus = .pending, resolvedSongId: String? = nil,
        canOpenSong: Bool = false, messageToRequester: String? = nil, updated: Bool = false,
        notifyRequester: Bool = false, createdAt: String? = nil, updatedAt: String? = nil
    ) {
        self.id = id
        self.title = title
        self.songbook = songbook
        self.songNumber = songNumber
        self.language = language
        self.details = details
        self.status = status
        self.resolvedSongId = resolvedSongId
        self.canOpenSong = canOpenSong
        self.messageToRequester = messageToRequester
        self.updated = updated
        self.notifyRequester = notifyRequester
        self.createdAt = createdAt
        self.updatedAt = updatedAt
    }

    private enum CodingKeys: String, CodingKey {
        case id, title, songbook, songNumber, language, details, status, resolvedSongId, canOpenSong
        case messageToRequester, updated, notifyRequester, createdAt, updatedAt
    }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        title = try c.decode(String.self, forKey: .title)
        songbook = try c.decodeIfPresent(String.self, forKey: .songbook)
        songNumber = try c.decodeIfPresent(String.self, forKey: .songNumber)
        language = try c.decodeIfPresent(String.self, forKey: .language)
        details = try c.decodeIfPresent(String.self, forKey: .details)
        status = SongRequestStatus(word: try c.decodeIfPresent(String.self, forKey: .status) ?? "pending")
        resolvedSongId = try c.decodeIfPresent(String.self, forKey: .resolvedSongId)
        canOpenSong = try c.decodeIfPresent(Bool.self, forKey: .canOpenSong) ?? false
        messageToRequester = try c.decodeIfPresent(String.self, forKey: .messageToRequester)
        updated = try c.decodeIfPresent(Bool.self, forKey: .updated) ?? false
        notifyRequester = try c.decodeIfPresent(Bool.self, forKey: .notifyRequester) ?? false
        createdAt = try c.decodeIfPresent(String.self, forKey: .createdAt)
        updatedAt = try c.decodeIfPresent(String.self, forKey: .updatedAt)
    }
}

// MARK: - Set lists: recently deleted and earlier versions

/// A song inside a kept copy of a set list. A song the reader may not see arrives with a blank title
/// and `unavailable` true, and the screen shows "Song not available".
public struct KeptSetlistSong: Sendable, Equatable, Decodable {
    public let id: String
    public let title: String
    public let songbook: String?
    public let number: Int
    public let unavailable: Bool

    public init(id: String, title: String, songbook: String? = nil, number: Int = 0, unavailable: Bool = false) {
        self.id = id
        self.title = title
        self.songbook = songbook
        self.number = number
        self.unavailable = unavailable
    }

    private enum CodingKeys: String, CodingKey { case id, title, songbook, number, unavailable }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decodeIfPresent(String.self, forKey: .id) ?? ""
        title = try c.decodeIfPresent(String.self, forKey: .title) ?? ""
        songbook = try c.decodeIfPresent(String.self, forKey: .songbook)
        number = try c.decodeIfPresent(Int.self, forKey: .number) ?? 0
        unavailable = try c.decodeIfPresent(Bool.self, forKey: .unavailable) ?? false
    }
}

/// A deleted or expired set list still inside its 30 days.
public struct DeletedSetlist: Sendable, Equatable, Identifiable, Decodable {
    public var id: String { setlistId }
    public let setlistId: String
    public let name: String
    /// UTC, `YYYY-MM-DD HH:MM:SS`.
    public let deletedAt: String
    /// `deleted` or `expired`; any other word is kept as sent.
    public let reason: String
    /// UTC; the copy is tidied away after this.
    public let keepUntil: String
    public let songCount: Int
    public let songs: [KeptSetlistSong]

    public init(
        setlistId: String, name: String, deletedAt: String, reason: String, keepUntil: String,
        songCount: Int, songs: [KeptSetlistSong] = []
    ) {
        self.setlistId = setlistId
        self.name = name
        self.deletedAt = deletedAt
        self.reason = reason
        self.keepUntil = keepUntil
        self.songCount = songCount
        self.songs = songs
    }

    private enum CodingKeys: String, CodingKey { case setlistId, name, deletedAt, reason, keepUntil, songCount, songs }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        setlistId = try c.decode(String.self, forKey: .setlistId)
        name = try c.decodeIfPresent(String.self, forKey: .name) ?? ""
        deletedAt = try c.decodeIfPresent(String.self, forKey: .deletedAt) ?? ""
        reason = try c.decodeIfPresent(String.self, forKey: .reason) ?? "deleted"
        keepUntil = try c.decodeIfPresent(String.self, forKey: .keepUntil) ?? ""
        songs = try c.decodeIfPresent([KeptSetlistSong].self, forKey: .songs) ?? []
        songCount = try c.decodeIfPresent(Int.self, forKey: .songCount) ?? songs.count
    }
}

/// `setlists_deleted`. `available` false means this site keeps no copies yet (show "nothing here", not an error).
public struct DeletedSetlistsResult: Sendable, Equatable {
    public let available: Bool
    public let lists: [DeletedSetlist]
    public let unavailableSongs: [String]

    public init(available: Bool, lists: [DeletedSetlist], unavailableSongs: [String] = []) {
        self.available = available
        self.lists = lists
        self.unavailableSongs = unavailableSongs
    }
}

/// What `setlist_restore` made: a new list with a new id.
public struct RestoredSetlist: Sendable, Equatable {
    public let id: String
    public let oldId: String
    public let name: String
    public let songCount: Int

    public init(id: String, oldId: String, name: String, songCount: Int) {
        self.id = id
        self.oldId = oldId
        self.name = name
        self.songCount = songCount
    }
}

/// One earlier saved copy of a set list.
public struct SetlistVersion: Sendable, Equatable, Identifiable, Decodable {
    public var id: Int { versionId }
    public let versionId: Int
    /// UTC, `YYYY-MM-DD HH:MM:SS`.
    public let savedAt: String
    /// `overwritten`, `refused` and later words; kept as sent.
    public let reason: String
    /// `owner`, `collaborator` or `share_link`; kept as sent.
    public let changedByKind: String
    public let name: String
    public let songCount: Int
    public let songs: [KeptSetlistSong]

    public init(
        versionId: Int, savedAt: String, reason: String, changedByKind: String, name: String,
        songCount: Int, songs: [KeptSetlistSong] = []
    ) {
        self.versionId = versionId
        self.savedAt = savedAt
        self.reason = reason
        self.changedByKind = changedByKind
        self.name = name
        self.songCount = songCount
        self.songs = songs
    }

    private enum CodingKeys: String, CodingKey { case versionId, savedAt, reason, changedByKind, name, songCount, songs }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        versionId = try c.decode(Int.self, forKey: .versionId)
        savedAt = try c.decodeIfPresent(String.self, forKey: .savedAt) ?? ""
        reason = try c.decodeIfPresent(String.self, forKey: .reason) ?? ""
        changedByKind = try c.decodeIfPresent(String.self, forKey: .changedByKind) ?? "owner"
        name = try c.decodeIfPresent(String.self, forKey: .name) ?? ""
        songs = try c.decodeIfPresent([KeptSetlistSong].self, forKey: .songs) ?? []
        songCount = try c.decodeIfPresent(Int.self, forKey: .songCount) ?? songs.count
    }
}

/// `setlist_versions`. `available` false means this site keeps no earlier versions yet.
public struct SetlistVersionsResult: Sendable, Equatable {
    public let available: Bool
    public let versions: [SetlistVersion]
    public let unavailableSongs: [String]

    public init(available: Bool, versions: [SetlistVersion], unavailableSongs: [String] = []) {
        self.available = available
        self.versions = versions
        self.unavailableSongs = unavailableSongs
    }
}

// MARK: - Public profile

/// A song on a public profile; an unavailable one carries no title.
public struct PublicProfileSong: Sendable, Equatable, Decodable {
    public let unavailable: Bool
    public let title: String
    public let label: String
    public let url: String

    public init(unavailable: Bool, title: String = "", label: String = "", url: String = "") {
        self.unavailable = unavailable
        self.title = title
        self.label = label
        self.url = url
    }

    private enum CodingKeys: String, CodingKey { case unavailable, title, label, url }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        unavailable = try c.decodeIfPresent(Bool.self, forKey: .unavailable) ?? false
        title = try c.decodeIfPresent(String.self, forKey: .title) ?? ""
        label = try c.decodeIfPresent(String.self, forKey: .label) ?? ""
        url = try c.decodeIfPresent(String.self, forKey: .url) ?? ""
    }
}

/// A set list shown on a public profile.
public struct PublicProfileSetlist: Sendable, Equatable, Decodable {
    public let name: String
    public let url: String
    public let songCount: Int
    public let songs: [PublicProfileSong]

    public init(name: String, url: String, songCount: Int, songs: [PublicProfileSong] = []) {
        self.name = name
        self.url = url
        self.songCount = songCount
        self.songs = songs
    }
}

/// The picture on a public profile: a photo address or initials.
public struct PublicProfileAvatar: Sendable, Equatable, Decodable {
    /// `photo` or `initials`.
    public let type: String
    public let url: String?
    public let initials: String
    public let colour: String

    public init(type: String, url: String? = nil, initials: String = "", colour: String = "") {
        self.type = type
        self.url = url
        self.initials = initials
        self.colour = colour
    }
}

/// Somebody's public page (`public_profile` with a handle).
public struct PublicProfile: Sendable, Equatable, Decodable {
    public let handle: String
    public let displayName: String
    public let avatar: PublicProfileAvatar
    public let setlists: [PublicProfileSetlist]

    public init(handle: String, displayName: String, avatar: PublicProfileAvatar, setlists: [PublicProfileSetlist] = []) {
        self.handle = handle
        self.displayName = displayName
        self.avatar = avatar
        self.setlists = setlists
    }
}

/// One of my own view links, with whether it is shown on my public page.
public struct PublicProfileLink: Sendable, Equatable, Decodable {
    public let shareId: String
    public let name: String
    public let url: String
    public let shown: Bool
    public let songCount: Int

    public init(shareId: String, name: String, url: String, shown: Bool, songCount: Int) {
        self.shareId = shareId
        self.name = name
        self.url = url
        self.shown = shown
        self.songCount = songCount
    }
}

/// My own public-profile settings (`public_profile` with no handle, and `public_profile_update`'s `state`).
public struct PublicProfileSettings: Sendable, Equatable, Decodable {
    /// False when this site has not switched public profiles on; hide the section.
    public let available: Bool
    public let handle: String?
    public let isPublic: Bool
    /// True when an administrator has hidden the page.
    public let hidden: Bool
    public let hiddenReason: String?
    public let url: String?
    public let links: [PublicProfileLink]

    public init(
        available: Bool = false, handle: String? = nil, isPublic: Bool = false, hidden: Bool = false,
        hiddenReason: String? = nil, url: String? = nil, links: [PublicProfileLink] = []
    ) {
        self.available = available
        self.handle = handle
        self.isPublic = isPublic
        self.hidden = hidden
        self.hiddenReason = hiddenReason
        self.url = url
        self.links = links
    }

    private enum CodingKeys: String, CodingKey { case available, handle, isPublic, hidden, hiddenReason, url, links }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        available = try c.decodeIfPresent(Bool.self, forKey: .available) ?? false
        handle = try c.decodeIfPresent(String.self, forKey: .handle)
        isPublic = try c.decodeIfPresent(Bool.self, forKey: .isPublic) ?? false
        hidden = try c.decodeIfPresent(Bool.self, forKey: .hidden) ?? false
        hiddenReason = try c.decodeIfPresent(String.self, forKey: .hiddenReason)
        url = try c.decodeIfPresent(String.self, forKey: .url)
        links = try c.decodeIfPresent([PublicProfileLink].self, forKey: .links) ?? []
    }
}
