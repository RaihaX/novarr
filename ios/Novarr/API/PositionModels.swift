import Foundation

/// `GET novels/{id}/position`: where this series was last read, on any device.
struct PositionEnvelope: Decodable, Sendable, Equatable {
    var position: ReadingPosition?
    /// Only when `position` is this device's own: the last place another
    /// device stored before this one took over ("Jump to latest" can still
    /// go back there). Absent on older servers; a malformed one is ignored.
    var other: ReadingPosition?
    /// The furthest place any OTHER device has reached (by reading order),
    /// with `ahead` measured against the `chapter`/`progress` sent. "Jump to
    /// latest" and the prompt go here, never backwards. A malformed one is
    /// ignored (nil).
    var furthest: ReadingPosition?
    /// The server sent the `furthest` key (null or not). Older servers omit
    /// it: then the old rules on `position` / `other` apply.
    var hasFurthest = false

    enum CodingKeys: String, CodingKey {
        case position, other, furthest
    }

    init(position: ReadingPosition? = nil, other: ReadingPosition? = nil,
         furthest: ReadingPosition? = nil, hasFurthest: Bool = false) {
        self.position = position
        self.other = other
        self.furthest = furthest
        self.hasFurthest = hasFurthest || furthest != nil
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        position = try c.decodeIfPresent(ReadingPosition.self, forKey: .position)
        other = (try? c.decodeIfPresent(ReadingPosition.self, forKey: .other)) ?? nil
        hasFurthest = c.contains(.furthest)
        furthest = (try? c.decodeIfPresent(ReadingPosition.self, forKey: .furthest)) ?? nil
    }
}

struct ReadingPosition: Decodable, Sendable, Hashable {
    var chapterId: Int
    var chapterLabel: String?
    var chapterNumber: String?
    /// 0–100; null when the server only knows the chapter.
    var progress: Int?
    var downloaded: Bool?
    var deviceId: String?
    var deviceName: String?
    var at: Date?
    /// Seconds since `at` by the server's clock; compare against this, not wall clocks.
    var ageSeconds: Int?
    /// `other` and `furthest` only: further on in the series (a later chapter
    /// in reading order, or the same chapter further in) than `position`
    /// (for `other`) or than the chapter/progress the request sent (for
    /// `furthest`). False when missing.
    var ahead = false

    enum CodingKeys: String, CodingKey {
        case chapterId, chapterLabel, chapterNumber, progress, downloaded
        case deviceId, deviceName, at, ageSeconds, ahead
    }

    init(chapterId: Int, chapterLabel: String? = nil, chapterNumber: String? = nil, progress: Int? = nil,
         downloaded: Bool? = nil, deviceId: String? = nil, deviceName: String? = nil,
         at: Date? = nil, ageSeconds: Int? = nil, ahead: Bool = false) {
        self.ahead = ahead
        self.chapterId = chapterId
        self.chapterLabel = chapterLabel
        self.chapterNumber = chapterNumber
        self.progress = progress
        self.downloaded = downloaded
        self.deviceId = deviceId
        self.deviceName = deviceName
        self.at = at
        self.ageSeconds = ageSeconds
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        guard let chapterId = c.lenientInt(.chapterId) else {
            throw DecodingError.keyNotFound(
                CodingKeys.chapterId, .init(codingPath: decoder.codingPath, debugDescription: "Position without chapter_id"))
        }
        self.chapterId = chapterId
        chapterLabel = c.lenientString(.chapterLabel).flatMap { $0.isEmpty ? nil : $0 }
        chapterNumber = c.lenientString(.chapterNumber).flatMap { $0.isEmpty ? nil : $0 }
        progress = c.lenientInt(.progress)
        downloaded = c.lenientBool(.downloaded)
        deviceId = c.lenientString(.deviceId).flatMap { $0.isEmpty ? nil : $0 }
        deviceName = c.lenientString(.deviceName).flatMap { $0.isEmpty ? nil : $0 }
        at = c.lenientDate(.at)
        ageSeconds = c.lenientInt(.ageSeconds)
        ahead = c.lenientBool(.ahead) ?? false
    }
}
