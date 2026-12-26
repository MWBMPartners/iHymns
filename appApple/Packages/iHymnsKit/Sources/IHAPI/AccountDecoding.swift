// AccountDecoding.swift
// IHAPI
//
// ELI5: Turns each account answer from the server into a Swift value.
//
// DETAILED: #2300 phase A1. Decoders are `nonisolated static` like the other
// `*Decoding.swift` files so tests can feed them fixtures directly. A body that
// cannot be read as the expected shape throws `APIError.decoding`; small
// optional extras (a message, a count) fall back to a default instead, because
// the action itself already worked.
import Foundation
import IHModels

extension APIClient {
    nonisolated static func decodeMessage(from data: Data) -> String {
        struct Envelope: Decodable { let message: String? }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.message ?? ""
    }

    nonisolated static func decodeProfileUpdate(from data: Data) throws -> AuthUser {
        struct Envelope: Decodable { let user: AuthUser }
        do { return try JSONDecoder().decode(Envelope.self, from: data).user } catch { throw APIError.decoding }
    }

    nonisolated static func decodeAvatarService(from data: Data) -> String? {
        struct Envelope: Decodable { let avatarService: String?
            private enum CodingKeys: String, CodingKey { case avatarService = "avatar_service" } }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.avatarService
    }

    nonisolated static func decodeAccountDeletion(from data: Data) throws -> AccountDeletionResult {
        do { return try JSONDecoder().decode(AccountDeletionResult.self, from: data) } catch { throw APIError.decoding }
    }

    nonisolated static func decodeDevicesList(from data: Data) throws -> DevicesList {
        struct Envelope: Decodable {
            let devices: [LossyRow<SignedInDevice>]?
            let enrolKeys: [LossyRow<EnrolKeySummary>]?
        }
        do {
            let e = try JSONDecoder().decode(Envelope.self, from: data)
            return DevicesList(devices: (e.devices ?? []).compactMap(\.value), enrolKeys: (e.enrolKeys ?? []).compactMap(\.value))
        } catch { throw APIError.decoding }
    }

    nonisolated static func decodeDeviceName(from data: Data) -> String? {
        struct Envelope: Decodable { let deviceName: String? }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.deviceName
    }

    nonisolated static func decodeMySongRequests(from data: Data) throws -> [MySongRequest] {
        struct Envelope: Decodable { let requests: [LossyRow<MySongRequest>] }
        do { return try JSONDecoder().decode(Envelope.self, from: data).requests.compactMap(\.value) } catch { throw APIError.decoding }
    }

    nonisolated static func decodeMarkedCount(from data: Data) -> Int {
        struct Envelope: Decodable { let marked: Int? }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.marked ?? 0
    }

    nonisolated static func decodeRemovedCount(from data: Data) -> Int {
        struct Envelope: Decodable { let removed: Int? }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.removed ?? 0
    }

    nonisolated static func decodeClearedCount(from data: Data) -> Int {
        struct Envelope: Decodable { let cleared: Int? }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.cleared ?? 0
    }

    nonisolated static func decodePaused(from data: Data) -> Bool? {
        struct Envelope: Decodable { let paused: Bool? }
        return (try? JSONDecoder().decode(Envelope.self, from: data))?.paused
    }

    nonisolated static func decodeDeletedSetlists(from data: Data) throws -> DeletedSetlistsResult {
        struct Envelope: Decodable {
            let available: Bool?
            let lists: [LossyRow<DeletedSetlist>]?
            let unavailableSongs: [String]?
        }
        do {
            let e = try JSONDecoder().decode(Envelope.self, from: data)
            return DeletedSetlistsResult(
                available: e.available ?? false, lists: (e.lists ?? []).compactMap(\.value),
                unavailableSongs: e.unavailableSongs ?? []
            )
        } catch { throw APIError.decoding }
    }

    nonisolated static func decodeRestoredSetlist(from data: Data) throws -> RestoredSetlist {
        struct Inner: Decodable { let id: String; let oldId: String?; let name: String?; let songCount: Int? }
        struct Envelope: Decodable { let setlist: Inner }
        do {
            let s = try JSONDecoder().decode(Envelope.self, from: data).setlist
            return RestoredSetlist(id: s.id, oldId: s.oldId ?? "", name: s.name ?? "", songCount: s.songCount ?? 0)
        } catch { throw APIError.decoding }
    }

    nonisolated static func decodeSetlistVersions(from data: Data) throws -> SetlistVersionsResult {
        struct Envelope: Decodable {
            let available: Bool?
            let versions: [LossyRow<SetlistVersion>]?
            let unavailableSongs: [String]?
        }
        do {
            let e = try JSONDecoder().decode(Envelope.self, from: data)
            return SetlistVersionsResult(
                available: e.available ?? false, versions: (e.versions ?? []).compactMap(\.value),
                unavailableSongs: e.unavailableSongs ?? []
            )
        } catch { throw APIError.decoding }
    }

    nonisolated static func decodePublicProfile(from data: Data) throws -> PublicProfile {
        do { return try JSONDecoder().decode(PublicProfile.self, from: data) } catch { throw APIError.decoding }
    }

    nonisolated static func decodePublicProfileSettings(from data: Data) throws -> PublicProfileSettings {
        do { return try JSONDecoder().decode(PublicProfileSettings.self, from: data) } catch { throw APIError.decoding }
    }

    nonisolated static func decodePublicProfileState(from data: Data) throws -> PublicProfileSettings {
        struct Envelope: Decodable { let state: PublicProfileSettings }
        do { return try JSONDecoder().decode(Envelope.self, from: data).state } catch { throw APIError.decoding }
    }
}

/// A row that is skipped, not fatal, when it cannot be read.
private struct LossyRow<Value: Decodable>: Decodable {
    let value: Value?
    init(from decoder: Decoder) throws { value = try? Value(from: decoder) }
}
