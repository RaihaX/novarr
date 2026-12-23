import Foundation

/// The "read more recently on another device" prompt: the contract's client
/// rule as pure functions, so it can be tested without a reader on screen.
enum LatestPosition {
    /// Same-chapter positions closer than this (in percent points) aren't worth a prompt.
    static let minimumProgressGap = 5

    /// The contract's client rule. `localProgress` is this device's position in
    /// the opened chapter (0–100, nil meaning the top).
    static func shouldOffer(position: ReadingPosition?, deviceID: String, chapterID: Int,
                            localProgress: Int?, localNewer: Bool, declinedAt: Date?,
                            canOpen: Bool) -> Bool {
        // 1. Someone else (a known device) holds the latest position.
        guard let position, let other = position.deviceId, other != deviceID else { return false }
        // 2. Nothing read here since then is still waiting to be sent.
        guard !localNewer else { return false }
        // 3. It's somewhere else. Same chapter without a percentage means "here".
        if position.chapterId == chapterID {
            guard let theirs = position.progress,
                  abs(theirs - (localProgress ?? 0)) >= minimumProgressGap else { return false }
        }
        // 4. Not the exact position the user already turned down (or an older one).
        if let declinedAt {
            guard let at = position.at, at > declinedAt else { return false }
        }
        // 5. We can actually open it.
        return canOpen
    }

    /// The prompt's rule on a server that sends `furthest` (the furthest
    /// place another device has reached): offered only when that place is
    /// further on than here, so it never takes the reader backwards. Who
    /// wrote last, and unsent reading here, don't matter: `ahead` was worked
    /// out against where this reader is.
    static func shouldOfferFurthest(furthest: ReadingPosition?, deviceID: String, chapterID: Int,
                                    localProgress: Int?, declinedAt: Date?, canOpen: Bool) -> Bool {
        // 1. Another known device has been further on than here.
        guard let furthest, furthest.ahead,
              let other = furthest.deviceId, other != deviceID else { return false }
        // 2. In this chapter, far enough beyond here to be worth a prompt.
        if furthest.chapterId == chapterID {
            guard let theirs = furthest.progress,
                  theirs - (localProgress ?? 0) >= minimumProgressGap else { return false }
        }
        // 3. Not the place the user already turned down (or an older one).
        if let declinedAt {
            guard let at = furthest.at, at > declinedAt else { return false }
        }
        // 4. We can actually open it.
        return canOpen
    }

    /// What "Jump to latest" does with the server's answer.
    enum ManualDecision: Equatable {
        /// Go there (no banner, no confirmation).
        case go
        /// Nobody has a saved place for this series yet. (Not `none`, which
        /// `ManualDecision?` would read as nil: "couldn't reach the server".)
        case nothingSaved
        /// The latest place is this device's, or this device has read since
        /// (with `furthest`: no other device has been further on than here).
        case own
        /// The reader is already there (same chapter, within 1 point).
        case same
        /// The latest place is in a chapter that can't be opened here.
        case unavailable
    }

    /// Same-chapter positions this close (in percent points) count as "already there".
    static let manualSameGap = 1

    /// A manual decision and the position it is about (the one to go to,
    /// or to name in the note); nil for `own` and `nothingSaved`.
    struct ManualOutcome: Equatable {
        var decision: ManualDecision
        var target: ReadingPosition?
    }

    /// The manual rule: the button was tapped, so an earlier "Stay here" and
    /// the automatic prompt's 5-point gap don't apply. Rules 1, 2 and 5 of
    /// `shouldOffer` still do (whose position it is, newer reading here, and
    /// whether the chapter can be opened). `localNewer` is worked out as for
    /// the prompt: a position held here (behind the prompt, or during this
    /// check) is not newer reading, so the button goes and drops it, as the
    /// prompt's "Go to latest" does.
    ///
    /// The server keeps one position per reader, so once this device has
    /// sent any (a page turn is enough) the latest is its own. `other`, the
    /// last place another device stored before that, is then where the
    /// button goes, when it is further on than here: in this chapter more
    /// than 1 point beyond, or in another chapter the server says is ahead.
    /// `canOpen` / `canOpenOther`: whether each one's chapter opens here.
    static func manualDecision(position: ReadingPosition?, other: ReadingPosition? = nil,
                               deviceID: String, chapterID: Int, localProgress: Int?,
                               localNewer: Bool, canOpen: Bool, canOpenOther: Bool = false) -> ManualOutcome {
        guard let position else { return ManualOutcome(decision: .nothingSaved) }
        let mine = position.deviceId == deviceID
        if !mine && !localNewer {
            if position.chapterId == chapterID {
                // Same chapter without a percentage means "here", as in `shouldOffer`.
                guard let theirs = position.progress,
                      abs(theirs - (localProgress ?? 0)) > manualSameGap else {
                    return ManualOutcome(decision: .same, target: position)
                }
                return ManualOutcome(decision: .go, target: position)
            }
            return ManualOutcome(decision: canOpen ? .go : .unavailable, target: position)
        }
        // Another device's latest, but read past here and not sent yet: this
        // device is ahead (the server sends no `other` in that case).
        guard mine, let other else { return ManualOutcome(decision: .own) }
        if other.chapterId == chapterID {
            guard let theirs = other.progress, theirs - (localProgress ?? 0) > manualSameGap else {
                return ManualOutcome(decision: .own)
            }
            return ManualOutcome(decision: .go, target: other)
        }
        guard other.ahead else { return ManualOutcome(decision: .own) }
        return ManualOutcome(decision: canOpenOther ? .go : .unavailable, target: other)
    }

    /// The manual rule on a server that sends `furthest`: go to the furthest
    /// place another device has reached when it is further on than here,
    /// never backwards. In this chapter that means more than 1 point beyond
    /// (else `own`); in another chapter, wherever the server says it's ahead
    /// (`unavailable` when that chapter can't be opened here). Whose write
    /// was last and unsent reading here don't matter. `canOpen` is about
    /// `furthest`'s chapter.
    static func manualFurthestDecision(position: ReadingPosition?, furthest: ReadingPosition?,
                                       chapterID: Int, localProgress: Int?, canOpen: Bool) -> ManualOutcome {
        guard position != nil || furthest != nil else { return ManualOutcome(decision: .nothingSaved) }
        guard let furthest, furthest.ahead else { return ManualOutcome(decision: .own) }
        if furthest.chapterId == chapterID {
            guard let theirs = furthest.progress, theirs - (localProgress ?? 0) > manualSameGap else {
                return ManualOutcome(decision: .own)
            }
            return ManualOutcome(decision: .go, target: furthest)
        }
        return ManualOutcome(decision: canOpen ? .go : .unavailable, target: furthest)
    }

    /// The note "Jump to latest" leaves in the reader; nil `decision` means
    /// the server couldn't be asked (offline, an error, or no answer in time).
    static func manualMessage(_ decision: ManualDecision?, position: ReadingPosition?) -> String {
        guard let decision else { return "Couldn't reach the server to check." }
        let device = position?.deviceName ?? "another device"
        let when = position?.ageSeconds.map(relativeTime) ?? "recently"
        let chapter = position.map(chapterName) ?? "another chapter"
        switch decision {
        case .go:
            let percent = position?.progress.map { " · \($0)%" } ?? ""
            return "Moved to \(chapter)\(percent), from \(device), \(when)."
        case .own: return "You're already at the furthest place you've read."
        case .same: return "Already there. Last read on \(device), \(when)."
        case .nothingSaved: return "No saved place for this book yet."
        case .unavailable: return "The latest place is in \(chapter), which isn't downloaded yet."
        }
    }

    /// "Chapter 124: The Gate", else "Chapter 124", else "Another chapter".
    static func chapterName(for position: ReadingPosition) -> String {
        position.chapterLabel
            ?? position.chapterNumber.map { "Chapter \($0)" }
            ?? "Another chapter"
    }

    /// Rule 2: any local read-state write for the series recorded fewer than
    /// `ageSeconds` ago is newer than the server's position. Only differences
    /// against this device's clock are used.
    static func localIsNewer(localWriteTimes: [Date], ageSeconds: Int?, now: Date) -> Bool {
        guard let ageSeconds else { return false }
        return localWriteTimes.contains { now.timeIntervalSince($0) < Double(ageSeconds) }
    }

    /// "Chapter 124: The Gate · 40% was read on Kindle 2 hours ago. Go there?"
    static func message(for position: ReadingPosition) -> String {
        let chapter = chapterName(for: position)
        let percent = position.progress.flatMap { (1...99).contains($0) ? " · \($0)%" : nil } ?? ""
        let device = position.deviceName ?? "another device"
        let when = position.ageSeconds.map(relativeTime) ?? "recently"
        return "\(chapter)\(percent) was read on \(device) \(when). Go there?"
    }

    /// "just now", "5 minutes ago", "yesterday", "3 weeks ago"…
    static func relativeTime(ageSeconds: Int) -> String {
        let seconds = max(0, ageSeconds)
        let minute = 60, hour = 3_600, day = 86_400, week = 604_800, month = 2_592_000, year = 31_536_000
        switch seconds {
        case ..<minute: return "just now"
        case ..<hour: return ago(seconds / minute, "minute")
        case ..<day: return ago(seconds / hour, "hour")
        case ..<(2 * day): return "yesterday"
        case ..<week: return ago(seconds / day, "day")
        case ..<month: return ago(seconds / week, "week")
        case ..<year: return ago(max(1, seconds / month), "month")
        default: return ago(seconds / year, "year")
        }
    }

    private static func ago(_ count: Int, _ unit: String) -> String {
        "\(count) \(unit)\(count == 1 ? "" : "s") ago"
    }

    /// Paragraph to show for a 0–100 position; nil means the top.
    static func paragraphIndex(progress: Int, paragraphCount: Int) -> Int? {
        guard progress > 0, paragraphCount > 1 else { return nil }
        let fraction = Double(min(progress, 100)) / 100
        return Int((fraction * Double(paragraphCount - 1)).rounded())
    }
}

extension LatestPosition {
    /// Seconds in the background after which coming back re-checks the position.
    static let resumeCheckDelay: TimeInterval = 60

    /// Back in the foreground: re-check when the reader was away long enough
    /// for another device to have moved on.
    static func shouldRecheck(backgroundedAt: Date?, now: Date) -> Bool {
        guard let backgroundedAt else { return false }
        return now.timeIntervalSince(backgroundedAt) >= resumeCheckDelay
    }
}

/// Holds this device's scroll position back while a latest-position check is
/// open (asking the server, or its prompt still unanswered), so an older spot
/// here can't replace another device's newer one before the user has chosen.
/// Positions are still tracked; each transition says what to do with the
/// one waiting to be sent.
///
/// It also holds for a look-up: a chapter opened at a highlight is checked,
/// not read, so nothing about the position there goes out (no position, no
/// check) until the reader moves to another chapter. Its end being on screen
/// marks nothing until the reader has scrolled or turned a page themselves
/// (`endWaitsForMove`); from then on reaching the end marks it read, flagged
/// `lookup` so the server leaves the series' latest position alone. The web
/// (`?lookup=1`) and Android do the same.
struct PositionHold: Equatable {
    enum Release: Equatable {
        /// Still holding: leave the position unsent.
        case keep
        /// Hold over: send the position as usual.
        case send
        /// Drop the position; it must not reach the server.
        case discard
    }

    struct Check: Equatable {
        let round: Int
        /// The chapter shown when the check started; the offer is only
        /// evaluated while this is still the chapter on screen.
        let chapterId: Int
        /// Started by "Jump to latest".
        var manual = false
    }

    /// The check waiting for the server's answer, if any.
    private(set) var check: Check?
    /// A prompt is on screen and unanswered.
    private(set) var offerShown = false
    /// The chapter on screen was opened as a look-up.
    private(set) var lookup = false
    /// The look-up's end doesn't count yet: a short chapter, or a passage near
    /// the end, shows it without anything having been read.
    private(set) var endWaitsForMove = false
    /// Where the reader was (0–100) when the prompt appeared; nil until known
    /// (then the first position tracked after it sets it).
    private(set) var offerBaseline: Int?
    /// The reader has moved off `offerBaseline` since the prompt appeared.
    private(set) var movedSinceOffer = false
    /// Leaving ended an automatic check before it answered (a Control Centre
    /// blip is enough): it runs again on coming back (`takeCutShort`).
    private(set) var checkCutShort = false
    private var rounds = 0

    var isHolding: Bool { lookup || check != nil || offerShown }

    /// The reader opens a chapter as a look-up (at a highlight). `moved`: it
    /// takes the place of one whose reader had moved already.
    mutating func startLookup(moved: Bool = false) {
        lookup = true
        endWaitsForMove = !moved
    }

    /// The reader scrolled or turned a page themselves (not the app going to
    /// the passage, a restored position or a new layout).
    mutating func movedByHand() {
        endWaitsForMove = false
    }

    /// Whether the end of the chapter marks it read. `finished`: it was read
    /// to its end whatever was scrolled (read aloud), which waits for no move.
    func endCounts(finished: Bool = false) -> Bool { finished || !endWaitsForMove }

    /// A check starts (replacing any older one still waiting).
    mutating func startCheck(chapterId: Int, manual: Bool = false) -> Int {
        rounds += 1
        check = Check(round: rounds, chapterId: chapterId, manual: manual)
        checkCutShort = false
        return rounds
    }

    /// Back in the foreground: whether a check was cut short by leaving and
    /// must run again, whatever the time away. Asked once.
    mutating func takeCutShort() -> Bool {
        defer { checkCutShort = false }
        return checkCutShort
    }

    func isCurrent(_ round: Int) -> Bool { check?.round == round }

    /// The check ended: answer evaluated, request failed, or timed out.
    /// A stale round (superseded or already ended) changes nothing.
    /// `progress` is where the reader is as an offer appears: reading on
    /// from there is measured against it (`readerMoved`).
    mutating func resolveCheck(_ round: Int, offered: Bool, at progress: Int? = nil) -> Release {
        guard isCurrent(round) else { return .keep }
        check = nil
        if offered {
            offerShown = true
            offerBaseline = progress
            movedSinceOffer = false
        }
        return isHolding ? .keep : .send
    }

    /// "Go to latest": the position here is dropped.
    mutating func goToLatest() -> Release {
        closeOffer()
        return .discard
    }

    /// "Stay here": the position here goes out.
    mutating func stay() -> Release {
        closeOffer()
        return isHolding ? .keep : .send
    }

    /// Reaching the end of the chapter dismisses the prompt (the read mark
    /// itself is written regardless of the hold).
    mutating func dismissOffer() -> Release {
        closeOffer()
        return isHolding ? .keep : .send
    }

    /// A position tracked while the prompt is up. Reading on (at least the
    /// prompt's 5 points from where the reader was when it appeared) is an
    /// implicit "Stay here": the prompt closes, no decline is stored, and the
    /// position goes out once nothing else holds it. True when that happened.
    /// Only positions the reader reports count (the restored scroll position
    /// isn't reported), so laying the chapter out is never taken for reading.
    mutating func readerMoved(to progress: Int) -> Bool {
        guard offerShown else { return false }
        guard let base = offerBaseline else {
            offerBaseline = progress
            return false
        }
        if progress != base { movedSinceOffer = true }
        guard abs(progress - base) >= LatestPosition.minimumProgressGap else { return false }
        closeOffer()
        return true
    }

    /// The same place now counts as `new`, without the reader having moved
    /// (two comic pages side by side count as the second one), so an open
    /// prompt doesn't take the difference for reading on.
    mutating func stillAt(_ new: Int, was old: Int) {
        if offerShown, offerBaseline == old { offerBaseline = new }
    }

    /// Moving to another chapter: an implicit "stay", and the check (made
    /// for the chapter being left) no longer applies. Leaving a look-up
    /// drops its position; the next chapter is read as usual.
    mutating func moveOn() -> Release {
        closeOffer()
        check = nil
        defer {
            lookup = false
            endWaitsForMove = false
        }
        return lookup ? .discard : .send
    }

    /// Leaving the reader (locked, backgrounded, another app, or closed).
    /// The app may never come back, so nothing stays in memory only: a
    /// check still waiting ends without an offer, and the position goes out,
    /// even with the prompt still up when the reader has moved since it
    /// appeared (that is real reading). Dropped only for a look-up, or when
    /// the prompt is up and nothing moved (the place here is the old one the
    /// prompt is about). The prompt itself stays up for when the reader
    /// comes back.
    /// An automatic check ended this way is remembered (`checkCutShort`);
    /// a manual one just ends.
    mutating func leaving() -> Release {
        if let check, !check.manual, !lookup { checkCutShort = true }
        check = nil
        if lookup { return .discard }
        if offerShown { return movedSinceOffer ? .send : .discard }
        return .send
    }

    private mutating func closeOffer() {
        offerShown = false
        offerBaseline = nil
        movedSinceOffer = false
    }
}

/// Positions the user answered "Stay here" to, per server and series, so the
/// same one isn't offered again.
struct LatestPositionDeclines {
    static let defaultsKey = "latestPositionDeclined"

    let defaults: UserDefaults
    let server: URL?
    /// The signed-in user; nil with auth off (keeps the keys from before accounts).
    var userId: Int? = nil

    func declinedAt(novelId: Int) -> Date? {
        let stored = defaults.dictionary(forKey: Self.defaultsKey) as? [String: Double]
        return stored?[key(novelId)].map { Date(timeIntervalSince1970: $0) }
    }

    func decline(_ at: Date, novelId: Int) {
        var stored = (defaults.dictionary(forKey: Self.defaultsKey) as? [String: Double]) ?? [:]
        stored[key(novelId)] = at.timeIntervalSince1970
        defaults.set(stored, forKey: Self.defaultsKey)
    }

    private func key(_ novelId: Int) -> String {
        let account = userId.map { "|user-\($0)" } ?? ""
        return "\(server?.absoluteString ?? "")\(account)#\(novelId)"
    }
}

extension PendingWrite.Kind {
    /// Writes that move the series' latest position on the server (bulk
    /// marking, marking unread, highlights and a look-up's read mark don't).
    var movesPosition: Bool {
        switch self {
        case .progress(_, let progress, let read): progress != nil || read
        case .setRead(_, let read): read
        case .bulkRead, .highlight, .audiobookBookmark, .lookupRead: false
        }
    }
}
