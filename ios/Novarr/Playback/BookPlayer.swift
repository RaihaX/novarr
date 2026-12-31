import AVFoundation
import Foundation

/// The audio engine under `ListeningModel`: an AVQueuePlayer over one
/// audiobook's parts (pre-signed URLs, or this device's downloaded files),
/// played back to back. It only knows (part, offset in part); the model maps
/// that to whole-book positions (`AudiobookTimeline`).
///
/// Two items are queued at a time (the one playing and the next), so a part
/// change is seamless without opening every file of a 40-part book at once.
@MainActor
final class BookPlayer {
    enum Event: Sendable {
        /// Playing, paused, waiting for data or a part change: read the state again.
        case changed
        /// The last part played to its end.
        case ended
        /// The part playing (or about to) couldn't play; `network`: for want of a connection.
        case failed(String, network: Bool)
    }

    let player = AVQueuePlayer()
    var onEvent: (Event) -> Void = { _ in }

    private var urls: [URL] = []
    /// Which part each queued item is.
    private var parts: [ObjectIdentifier: Int] = [:]
    /// Items that left the queue without playing to their end: the queue moves past one that fails.
    private var passed: [ObjectIdentifier: Int] = [:]
    private var observations: [NSKeyValueObservation] = []
    private var itemObservations: [ObjectIdentifier: NSKeyValueObservation] = [:]
    private var notificationTokens: [NSObjectProtocol] = []
    private var speed: Float = 1
    /// The part a seek is moving to (the queue is being rebuilt), for positions read meanwhile.
    private var pendingPosition: (part: Int, offsetMs: Int64)?
    /// The seek under way. A new one calls off the last, whose end then arrives while the new one still runs.
    private var seeks = LatestOnly()
    /// The last seek ended before its part was ready: until it is, the part may still say 0.
    private var settlesWhenReady = false
    /// The last offset read in each part while it could play, for one that failed since.
    private var offsets: [Int: Int64] = [:]
    /// Asked to play and not paused since: a part put on the player late follows it.
    private var playRequested = false

    init() {
        player.actionAtItemEnd = .advance
        observations = Self.observe(player) { [weak self] in self?.currentItemChanged() } onState: { [weak self] in
            self?.onEvent(.changed)
        }
        let center = NotificationCenter.default
        notificationTokens.append(center.addObserver(forName: AVPlayerItem.didPlayToEndTimeNotification, object: nil,
                                                     queue: .main) { [weak self] note in
            let item = note.object.map { ObjectIdentifier($0 as AnyObject) }
            MainActor.assumeIsolated { self?.itemEnded(item) }
        })
        notificationTokens.append(center.addObserver(forName: AVPlayerItem.failedToPlayToEndTimeNotification, object: nil,
                                                     queue: .main) { [weak self] note in
            let item = note.object.map { ObjectIdentifier($0 as AnyObject) }
            let failure = PartFailure(note.userInfo?[AVPlayerItemFailedToPlayToEndTimeErrorKey] as? Error)
            MainActor.assumeIsolated { self?.itemFailed(item, failure) }
        })
    }

    /// Parts are on the player.
    var hasItems: Bool { !urls.isEmpty }

    var isPlaying: Bool { player.timeControlStatus == .playing }

    /// Asked to play, waiting for data.
    var isBuffering: Bool { player.timeControlStatus == .waitingToPlayAtSpecifiedRate }

    /// Wants to play (playing or buffering).
    var wantsToPlay: Bool { player.rate != 0 || player.timeControlStatus != .paused }

    /// The part playing (or about to after a seek), and where in it.
    var position: (part: Int, offsetMs: Int64)? {
        guard hasItems else { return nil }
        if let pendingPosition { return pendingPosition }
        guard let item = player.currentItem, let part = parts[ObjectIdentifier(item)] else { return nil }
        if item.status == .failed { return (part, offsets[part] ?? 0) }
        let seconds = item.currentTime().seconds
        let offset = seconds.isFinite ? Int64((seconds * 1000).rounded()) : 0
        offsets[part] = offset
        return (part, offset)
    }

    var volume: Float {
        get { player.volume }
        set { player.volume = min(max(newValue, 0), 1) }
    }

    /// Puts `urls` on the player at `part` / `offsetMs`, playing if `play`.
    func load(_ urls: [URL], part: Int, offsetMs: Int64, speed: Double, play: Bool) {
        self.urls = urls
        self.speed = Float(speed)
        player.defaultRate = Float(speed)
        rebuild(from: part, offsetMs: offsetMs, play: play)
    }

    /// Moves to `part` / `offsetMs`: within the current part a plain seek, else the queue is rebuilt.
    func seek(part: Int, offsetMs: Int64) {
        guard hasItems else { return }
        if let item = player.currentItem, parts[ObjectIdentifier(item)] == part {
            pendingPosition = (part, offsetMs)
            let seek = beginSeek()
            item.seek(to: Self.time(offsetMs), toleranceBefore: .zero, toleranceAfter: .zero) { [weak self] _ in
                Task { @MainActor in self?.seekEnded(seek) }
            }
        } else {
            rebuild(from: part, offsetMs: offsetMs, play: wantsToPlay)
        }
    }

    func play() {
        guard hasItems else { return }
        playRequested = true
        player.playImmediately(atRate: speed)
    }

    func pause() {
        playRequested = false
        player.pause()
    }

    func setSpeed(_ speed: Double) {
        self.speed = Float(speed)
        player.defaultRate = Float(speed)
        if player.rate != 0 { player.rate = Float(speed) }
    }

    /// Nothing on the player any more.
    func clear() {
        pause()
        player.removeAllItems()
        urls = []
        parts = [:]
        passed = [:]
        itemObservations = [:]
        pendingPosition = nil
        offsets = [:]
        volume = 1
    }

    // Internals

    private func rebuild(from part: Int, offsetMs: Int64, play: Bool) {
        playRequested = play
        offsets = [:]
        player.pause()
        player.removeAllItems()
        parts = [:]
        passed = [:]
        itemObservations = [:]
        guard urls.indices.contains(part) else { return }
        offsets[part] = offsetMs
        let first = makeItem(part)
        player.insert(first, after: nil)
        if urls.indices.contains(part + 1) { player.insert(makeItem(part + 1), after: first) }
        pendingPosition = (part, offsetMs)
        let seek = beginSeek()
        if offsetMs > 0 {
            player.seek(to: Self.time(offsetMs), toleranceBefore: .zero, toleranceAfter: .zero) { [weak self] _ in
                Task { @MainActor in self?.seekEnded(seek) }
            }
        } else {
            pendingPosition = nil
        }
        if play { player.playImmediately(atRate: speed) }
        onEvent(.changed)
    }

    /// A seek is over. In a part that failed it went nowhere: the place asked
    /// for stands (the part itself would say 0, and that would be recorded).
    /// One that a newer seek called off changes nothing.
    private func seekEnded(_ seek: Int) {
        guard seeks.isLatest(seek), player.currentItem?.status != .failed else { return }
        if player.currentItem?.status == .unknown {
            settlesWhenReady = true
        } else {
            pendingPosition = nil
        }
    }

    private func beginSeek() -> Int {
        settlesWhenReady = false
        return seeks.begin()
    }

    private func itemReady(_ item: ObjectIdentifier) {
        guard settlesWhenReady, let part = parts[item] ?? passed[item], pendingPosition?.part == part else { return }
        settlesWhenReady = false
        pendingPosition = nil
    }

    private func makeItem(_ part: Int) -> AVPlayerItem {
        let item = AVPlayerItem(asset: AVURLAsset(url: urls[part]))
        item.audioTimePitchAlgorithm = .timeDomain
        item.preferredForwardBufferDuration = 60
        let id = ObjectIdentifier(item)
        parts[id] = part
        passed[id] = nil
        itemObservations[id] = Self.observeStatus(item) { [weak self] in
            self?.itemReady(id)
        } onFailure: { [weak self] failure in
            self?.itemFailed(id, failure)
        }
        return item
    }

    /// A new item is playing: queue the one after it.
    private func currentItemChanged() {
        guard let item = player.currentItem, let part = parts[ObjectIdentifier(item)] else {
            onEvent(.changed)
            return
        }
        // Forget items that already went by.
        let queued = Set(player.items().map(ObjectIdentifier.init))
        passed.merge(parts.filter { !queued.contains($0.key) }) { _, new in new }
        parts = parts.filter { queued.contains($0.key) }
        itemObservations = itemObservations.filter { queued.contains($0.key) }
        let lastQueued = player.items().last.flatMap { parts[ObjectIdentifier($0)] } ?? part
        if lastQueued == part, urls.indices.contains(part + 1) {
            player.insert(makeItem(part + 1), after: player.items().last)
        }
        onEvent(.changed)
    }

    private func itemEnded(_ item: ObjectIdentifier?) {
        guard let item, let part = parts[item] ?? passed[item] else { return }
        parts[item] = nil
        passed[item] = nil
        if part == urls.count - 1 {
            onEvent(.ended)
        } else if !parts.values.contains(part + 1) {
            // The next part failed while it was queued (`itemFailed`): it gets its try now.
            rebuild(from: part + 1, offsetMs: 0, play: playRequested)
        }
    }

    private func itemFailed(_ item: ObjectIdentifier?, _ failure: PartFailure) {
        guard let item, let part = parts[item] ?? passed[item] else { return }
        if let current = player.currentItem, let playing = parts[ObjectIdentifier(current)], playing < part {
            // Only queued: the part playing carries on, and this one is tried again when it is reached.
            if let queued = player.items().first(where: { ObjectIdentifier($0) == item }) { player.remove(queued) }
            parts[item] = nil
            itemObservations[item] = nil
            return
        }
        // The queue may be on the next part already: the place is still where this one stopped.
        if pendingPosition?.part != part { pendingPosition = (part, offsets[part] ?? 0) }
        onEvent(.failed(failure.message ?? "This audio couldn't be played.", network: failure.network))
    }

    private static func time(_ ms: Int64) -> CMTime { CMTime(value: max(ms, 0), timescale: 1000) }

    /// KVO with closures that are not main-actor isolated (AVFoundation may call them on any thread).
    private nonisolated static func observe(_ player: AVQueuePlayer, onItem: @escaping @MainActor () -> Void,
                                            onState: @escaping @MainActor () -> Void) -> [NSKeyValueObservation] {
        [
            player.observe(\.currentItem, options: [.new]) { _, _ in Task { @MainActor in onItem() } },
            player.observe(\.timeControlStatus, options: [.new]) { _, _ in Task { @MainActor in onState() } },
            player.observe(\.rate, options: [.new]) { _, _ in Task { @MainActor in onState() } },
        ]
    }

    private nonisolated static func observeStatus(_ item: AVPlayerItem, onReady: @escaping @MainActor () -> Void,
                                                  onFailure: @escaping @MainActor (PartFailure) -> Void) -> NSKeyValueObservation {
        item.observe(\.status, options: [.new]) { item, _ in
            if item.status == .readyToPlay { Task { @MainActor in onReady() } }
            guard item.status == .failed else { return }
            let failure = PartFailure(item.error)
            Task { @MainActor in onFailure(failure) }
        }
    }
}

/// Numbers things of which only the last one begun counts.
struct LatestOnly {
    private var latest = 0

    mutating func begin() -> Int {
        latest += 1
        return latest
    }

    func isLatest(_ number: Int) -> Bool { number == latest }
}

/// Why a part couldn't play.
struct PartFailure: Sendable, Equatable {
    var message: String?
    /// There was no connection, or it dropped (AVFoundation wraps the URL error in its own).
    var network: Bool

    init(_ error: Error?) {
        message = error?.localizedDescription
        network = Self.isNetwork(error as NSError?)
    }

    private static let networkCodes: Set<Int> = [
        NSURLErrorNotConnectedToInternet, NSURLErrorNetworkConnectionLost, NSURLErrorTimedOut,
        NSURLErrorCannotFindHost, NSURLErrorCannotConnectToHost, NSURLErrorDNSLookupFailed,
        NSURLErrorDataNotAllowed, NSURLErrorInternationalRoamingOff, NSURLErrorCallIsActive,
        NSURLErrorSecureConnectionFailed,
    ]

    private static func isNetwork(_ error: NSError?) -> Bool {
        guard let error else { return false }
        if error.domain == NSURLErrorDomain, networkCodes.contains(error.code) { return true }
        return isNetwork(error.userInfo[NSUnderlyingErrorKey] as? NSError)
    }
}
