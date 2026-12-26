// ServerTimestamp.swift
// IHFeatures
//
// ELI5: The server writes times as UTC text, sometimes "2026-12-26 03:15:00" and sometimes "2026-12-26T03:15:00Z".
// This reads either one, always as UTC, and turns it into a date the app can show.
//
// DETAILED: #2300 phase A7. The twin of `normaliseServerTimestamp()` in `js/utils/datetime.js`: a space becomes `T`,
// and text with no zone is read as UTC (reading it as local would make every age wrong by the reader's offset). Pure,
// so the tests can pin it. A value that cannot be read gives nil and the screen leaves the line out.
import Foundation

enum ServerTimestamp {
    /// The date for `value`, or nil when it cannot be read.
    static func parse(_ value: String?) -> Date? {
        guard let trimmed = value?.trimmingCharacters(in: .whitespacesAndNewlines), !trimmed.isEmpty else { return nil }
        var iso = trimmed.replacingOccurrences(of: " ", with: "T")
        let hasZone = iso.hasSuffix("Z") || iso.range(of: #"[+-]\d\d:?\d\d$"#, options: .regularExpression) != nil
        if !hasZone { iso += "Z" }
        let withFraction = ISO8601DateFormatter()
        withFraction.formatOptions = [.withInternetDateTime, .withFractionalSeconds]
        if let date = withFraction.date(from: iso) { return date }
        let plain = ISO8601DateFormatter()
        plain.formatOptions = [.withInternetDateTime]
        return plain.date(from: iso)
    }

    /// The calendar date of `date` in UTC, in the reader's language, with the zone named in words
    /// ("26 December 2026 (UTC)"). The label is always present: the reminder email names the UTC date too.
    static func utcDateText(_ date: Date) -> String {
        let formatter = DateFormatter()
        formatter.locale = .autoupdatingCurrent
        formatter.timeZone = TimeZone(identifier: "UTC")
        formatter.dateStyle = .long
        formatter.timeStyle = .none
        return formatter.string(from: date) + " (UTC)"
    }

    /// "3 days ago" and the like, in plain words that match the website (`relativeTime` in `devices.js`).
    static func ageText(from date: Date, now: Date) -> String {
        let secs = Int((now.timeIntervalSince(date)).rounded())
        if secs < 90 { return "just now" }
        let mins = Int((Double(secs) / 60).rounded())
        if mins < 60 { return mins == 1 ? "1 minute ago" : "\(mins) minutes ago" }
        let hours = Int((Double(mins) / 60).rounded())
        if hours < 24 { return hours == 1 ? "1 hour ago" : "\(hours) hours ago" }
        let days = Int((Double(hours) / 24).rounded())
        if days < 30 { return days == 1 ? "1 day ago" : "\(days) days ago" }
        let months = Int((Double(days) / 30).rounded())
        if months < 12 { return months == 1 ? "1 month ago" : "\(months) months ago" }
        let years = Int((Double(months) / 12).rounded())
        return years == 1 ? "1 year ago" : "\(years) years ago"
    }
}
