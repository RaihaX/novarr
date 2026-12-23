import Foundation

/// One of the system's voices. `id` is the system's own, remembered as the choice.
struct SpeechVoice: Identifiable, Equatable, Sendable {
    enum Quality: Int, Sendable { case standard, enhanced, premium }

    var id: String
    var name: String
    /// "Australia", "United States".
    var region: String
    var quality = Quality.standard

    /// Under the name in the list: "Australia", "Australia · Enhanced".
    var detail: String {
        switch quality {
        case .standard: region
        case .enhanced: "\(region) · Enhanced"
        case .premium: "\(region) · Premium"
        }
    }
}

/// Read-aloud's rules, the website's (resources/js/reader/tts.js; android
/// domain/ReadAloud.kt): what is spoken, where it starts and carries on, and
/// what comes after each paragraph. Pure: the voice and the reader are
/// `ReadAloudModel`'s.
enum ReadAloud {
    /// The chapters' language. The server doesn't say what language a chapter
    /// is in, and the website speaks in its page's language, which is English.
    static let language = "en"

    /// The website's "Voice speed" choices.
    static let speeds: [Double] = [0.8, 1, 1.25, 1.5]

    static func validSpeed(_ speed: Double?) -> Double {
        speeds.first { choice in speed.map { abs(choice - $0) < 0.01 } ?? false } ?? 1
    }

    /// "0.8×", "1×", "1.25×".
    static func speedLabel(_ speed: Double) -> String {
        (speed == speed.rounded() ? String(Int(speed)) : String(speed)) + "×"
    }

    /// A chapter as it is spoken: its paragraphs with something in them, in
    /// order. A position counts only those.
    struct Script: Equatable {
        private let paragraphs: [String]
        private let spoken: [Int]

        init(_ paragraphs: [String]) {
            self.paragraphs = paragraphs
            spoken = paragraphs.indices.filter { index in
                paragraphs[index].contains { !$0.isWhitespace }
            }
        }

        var count: Int { spoken.count }

        /// The chapter's paragraph at `position`.
        func paragraph(at position: Int) -> Int { spoken[position] }
        func text(at position: Int) -> String { paragraphs[spoken[position]] }

        /// Where to start with `paragraph` the first on screen: it, or the
        /// next one with text (else the last). Nil: nothing to read.
        func position(from paragraph: Int) -> Int? {
            guard !spoken.isEmpty else { return nil }
            return spoken.firstIndex { $0 >= paragraph } ?? spoken.count - 1
        }
    }

    enum Next: Equatable {
        case paragraph(Int)
        /// Carry on into the next chapter, from its first paragraph.
        case chapter
        /// The end: no next chapter, or the server hasn't downloaded it yet.
        case stop
    }

    /// What follows the paragraph at `position` of `count`.
    static func after(position: Int, count: Int, nextChapterReady: Bool) -> Next {
        if position + 1 < count { return .paragraph(position + 1) }
        return nextChapterReady ? .chapter : .stop
    }

    /// Where to go on in `paragraph` after a pause at the UTF-16 offset
    /// `heard`: the start of that sentence. (A call can take the voice away
    /// for good, so a pause always ends the speech and a new one goes on.)
    static func resumeOffset(in paragraph: String, heard: Int) -> Int {
        guard heard > 0, heard < paragraph.utf16.count else { return 0 }
        var start = 0
        paragraph.enumerateSubstrings(in: paragraph.startIndex..., options: [.bySentences, .substringNotRequired]) { _, range, _, stop in
            let offset = range.lowerBound.utf16Offset(in: paragraph)
            if offset > heard { stop = true } else { start = offset }
        }
        return start
    }

    /// How far down a paragraph `height` points tall the scrolled reader
    /// should be, 0–1, with the voice at `offset` of its `length` characters.
    /// Nil: it fits on the screen, and is simply centred. It moves on in
    /// steps of half a screen, not with every word.
    static func scrollFraction(offset: Int, length: Int, height: CGFloat, viewport: CGFloat) -> Double? {
        guard viewport > 0, length > 0, height > viewport else { return nil }
        let spoken = min(max(Double(offset) / Double(length), 0), 1) * height
        let step = viewport / 2
        // Aligning the same fraction of the paragraph and of the screen puts
        // its top at the top at 0 and its bottom at the bottom at 1.
        return min((spoken / step).rounded(.down) * step / (height - viewport), 1)
    }

    /// The voices in the list's order: by region, then name, the better quality first.
    static func sorted(_ voices: [SpeechVoice]) -> [SpeechVoice] {
        voices.sorted {
            if $0.region != $1.region { return $0.region.localizedStandardCompare($1.region) == .orderedAscending }
            if $0.name != $1.name { return $0.name.localizedStandardCompare($1.name) == .orderedAscending }
            if $0.quality != $1.quality { return $0.quality.rawValue > $1.quality.rawValue }
            return $0.id < $1.id
        }
    }

    // MARK: What the reader is told

    static func status(position: Int, count: Int, loading: Bool) -> String {
        loading ? "Loading the next chapter…" : "Paragraph \(position + 1) of \(count)"
    }

    static let noVoice = "No English voice is installed. Add one in Settings › Accessibility › Spoken Content › Voices."
    static let failed = "Read-aloud stopped: the voice couldn't read this paragraph."
    static let soundBusy = "Another app is using the sound. Try again when it has finished."
}
