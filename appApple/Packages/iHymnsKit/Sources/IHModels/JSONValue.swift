// JSONValue.swift
// IHModels
//
// ELI5: A box that can hold ANY piece of JSON (text, number, yes/no, list,
// or a nested record) exactly as it arrived, so the app can carry along
// fields it does not understand and send them back unchanged.
//
// DETAILED (#2305 phase A1, plan docs/plans/set-list-service-2305.md): the web
// is about to add leader notes per song and a service plan with steps to a
// set list. The app's `Setlist` / `SetlistSongEntry` only knew a fixed set of
// keys, so its next sync would have written the set list back WITHOUT the new
// keys and wiped them. `Setlist.extras` / `SetlistSongEntry.extras` hold every
// key the app does not know about as a `JSONValue`, and encode them back.
// Integers stay integers (`.integer`), so `3` is never sent back as `3.0`.
import Foundation

public enum JSONValue: Sendable, Hashable, Codable {
    case null
    case bool(Bool)
    case integer(Int64)
    case double(Double)
    case string(String)
    case array([JSONValue])
    case object([String: JSONValue])

    public init(from decoder: Decoder) throws {
        let container = try decoder.singleValueContainer()
        if container.decodeNil() {
            self = .null
        } else if let value = try? container.decode(Bool.self) {
            self = .bool(value)
        } else if let value = try? container.decode(Int64.self) {
            self = .integer(value)
        } else if let value = try? container.decode(Double.self) {
            self = .double(value)
        } else if let value = try? container.decode(String.self) {
            self = .string(value)
        } else if let value = try? container.decode([JSONValue].self) {
            self = .array(value)
        } else {
            self = .object(try container.decode([String: JSONValue].self))
        }
    }

    public func encode(to encoder: Encoder) throws {
        var container = encoder.singleValueContainer()
        switch self {
        case .null: try container.encodeNil()
        case .bool(let value): try container.encode(value)
        case .integer(let value): try container.encode(value)
        case .double(let value): try container.encode(value)
        case .string(let value): try container.encode(value)
        case .array(let value): try container.encode(value)
        case .object(let value): try container.encode(value)
        }
    }
}

/// A coding key that can be any string — used to walk the keys a type does not know.
struct DynamicCodingKey: CodingKey {
    let stringValue: String
    let intValue: Int? = nil
    init(_ string: String) { stringValue = string }
    init?(stringValue: String) { self.stringValue = stringValue }
    init?(intValue: Int) { return nil }
}
