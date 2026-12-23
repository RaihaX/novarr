import Foundation
import Observation

/// The text reader a chapter is read aloud from: it keeps the place and
/// opens chapters, on screen or not.
@MainActor
protocol ReadAloudReader: AnyObject {
    /// `paragraph` (of the chapter) is being read: the reading position.
    func spoken(_ paragraph: Int)
    /// The chapter was read to its end.
    func readToEnd()
    /// The voice fell silent (paused or stopped): the last chance to send the
    /// position when the app is in the background.
    func fellSilent()
    /// Why read-aloud didn't start, or stopped.
    func tell(_ message: String)

    /// There is a next chapter and it can be read.
    var nextReady: Bool { get }
    /// The chapter before was read aloud too, in this go.
    var previousRead: Bool { get }
    /// Opens that chapter at its start: `ReadAloudModel.chapterReady` when it
    /// is loaded, `ReadAloudModel.leave` when it can't be.
    func openNext()
    func openPrevious()
}

/// Read-aloud for the whole app: speaks a chapter's paragraphs one after the
/// other, the way the website's reader does (`ReadAloud` has the rules;
/// android playback/ReadAloudModel.kt), and carries on into the next chapter.
/// It belongs to the reader that started it, and stops when that closes or
/// goes to another chapter; with the screen locked or the app in the
/// background it reads on.
@MainActor
@Observable
final class ReadAloudModel {
    struct Chapter: Equatable {
        var id: Int
        var title: String
        var series: String
        var paragraphs: [String]
    }

    struct State: Equatable {
        var chapterId: Int
        var title: String
        var series: String
        /// Counted over the paragraphs with text (`ReadAloud.Script`).
        var position: Int
        var count: Int
        /// The chapter's paragraph being read.
        var paragraph: Int
        /// Speaking, or about to; false: paused.
        var playing = true
        /// The next chapter is being opened.
        var loading = false

        var status: String { ReadAloud.status(position: position, count: count, loading: loading) }
    }

    /// The character being spoken (UTF-16), for keeping a long paragraph's
    /// line in view. Apart from `State`: it changes with every word.
    struct Place: Equatable {
        var chapterId: Int
        var paragraph: Int
        var offset: Int
    }

    /// Nil: read-aloud is off.
    private(set) var state: State?
    private(set) var place: Place?
    private(set) var speed: Double
    /// A `SpeechVoice.id`, or nil for the system default.
    private(set) var voice: String?

    /// Read-aloud takes the sound (true) or is done with it: the audiobook
    /// player pauses and lets go of the lock screen meanwhile (`AppModel` sets it).
    @ObservationIgnored var onHoldingSound: (Bool) -> Void = { _ in }

    @ObservationIgnored private let engine: any SpeechEngine
    @ObservationIgnored private let audio: any SpeechAudio
    @ObservationIgnored private let controls: any ReadAloudControlling
    @ObservationIgnored private let defaults: UserDefaults
    @ObservationIgnored private let now: () -> ContinuousClock.Instant
    @ObservationIgnored private let failureGrace: Duration

    private var reader: (any ReadAloudReader)?
    @ObservationIgnored private var script = ReadAloud.Script([])
    /// Where in the paragraph (UTF-16) the utterance starts.
    @ObservationIgnored private var from = 0
    /// Only the utterance last handed to the engine may move things on:
    /// stopping one can still report it.
    @ObservationIgnored private var current: Int?
    @ObservationIgnored private var utterances = 0
    /// Paused by a call or the like, to carry on when that is over.
    @ObservationIgnored private var resumeWhenFree = false
    @ObservationIgnored private var movedAt: ContinuousClock.Instant?

    init(engine: any SpeechEngine = SystemSpeechEngine(), audio: any SpeechAudio = SystemSpeechAudio(),
         controls: any ReadAloudControlling = ReadAloudControls(), defaults: UserDefaults = .standard,
         now: @escaping () -> ContinuousClock.Instant = { .now }, failureGrace: Duration = .seconds(1)) {
        self.engine = engine
        self.audio = audio
        self.controls = controls
        self.defaults = defaults
        self.now = now
        self.failureGrace = failureGrace
        speed = ReadAloud.validSpeed((defaults.object(forKey: ReaderKeys.readAloudSpeed) as? NSNumber)?.doubleValue)
        voice = defaults.string(forKey: ReaderKeys.readAloudVoice)
        engine.onEvent = { [weak self] in self?.heard($0) }
        audio.onEvent = { [weak self] in self?.sound($0) }
        controls.onCommand = { [weak self] in self?.command($0) }
    }

    // MARK: From the reader

    /// Reads `chapter` aloud from `paragraph`, the first on screen.
    func start(_ reader: any ReadAloudReader, chapter: Chapter, paragraph: Int) {
        let script = ReadAloud.Script(chapter.paragraphs)
        guard let position = script.position(from: paragraph) else { return }
        stop()
        onHoldingSound(true)
        self.reader = reader
        self.script = script
        state = State(chapterId: chapter.id, title: chapter.title, series: chapter.series, position: position,
                      count: script.count, paragraph: script.paragraph(at: position))
        showControls()
        go(position)
    }

    func isReading(_ reader: any ReadAloudReader) -> Bool { state != nil && self.reader === reader }

    /// The paragraph of this chapter being read, to be marked.
    func paragraph(in chapterId: Int) -> Int? {
        state.flatMap { $0.chapterId == chapterId ? $0.paragraph : nil }
    }

    /// The reading position is the paragraph being read, not what the screen
    /// shows (it follows the voice, with the paragraph in its middle): while
    /// it speaks, and just after a step to another paragraph while paused.
    func keepsPlace(_ reader: any ReadAloudReader) -> Bool {
        guard isReading(reader), let state else { return false }
        return state.playing || movedAt.map { now() - $0 < .seconds(1) } ?? false
    }

    /// The chapter `openNext` or `openPrevious` asked for is open.
    func chapterReady(_ reader: any ReadAloudReader, chapter: Chapter) {
        guard self.reader === reader, var state, state.loading else { return }
        script = ReadAloud.Script(chapter.paragraphs)
        guard let first = script.position(from: 0) else { return stop() }
        state.chapterId = chapter.id
        state.title = chapter.title
        state.series = chapter.series
        state.count = script.count
        state.loading = false
        self.state = state
        showControls()
        go(first)
    }

    /// Another reader has come up in the place of the one this started from,
    /// with the same chapter (the window's layout changed).
    func adopt(_ reader: any ReadAloudReader, chapterId: Int) {
        guard let state, state.chapterId == chapterId, !state.loading, self.reader !== reader else { return }
        self.reader = reader
    }

    /// `reader` closed, or went somewhere read-aloud didn't take it.
    func leave(_ reader: any ReadAloudReader) {
        if self.reader === reader { stop() }
    }

    // MARK: Controls

    func togglePlay() {
        if state?.playing == true { pause() } else { resume() }
    }

    func pause() {
        resumeWhenFree = false
        halt()
    }

    func resume() {
        guard let state, !state.playing else { return }
        resumeWhenFree = false
        onHoldingSound(true)
        self.state?.playing = true
        showControls()
        speak()
    }

    func previousParagraph() {
        guard let state, !state.loading else { return }
        go(max(state.position - 1, 0))
    }

    func nextParagraph() {
        if state?.loading == false { moveOn() }
    }

    /// The lock screen's and a headset's "next": the next chapter, as on the website.
    func nextChapter() {
        guard state?.loading == false, reader?.nextReady == true else { return }
        playAgain()
        openChapter { $0.openNext() }
    }

    /// "Previous": the chapter before if it was read aloud too, else this one from its start.
    func previousChapter() {
        guard state?.loading == false else { return }
        playAgain()
        if reader?.previousRead == true { openChapter { $0.openPrevious() } } else { go(0) }
    }

    /// Reading on in the new speed starts the paragraph again, as on the website.
    func setSpeed(_ speed: Double) {
        self.speed = ReadAloud.validSpeed(speed)
        defaults.set(self.speed, forKey: ReaderKeys.readAloudSpeed)
        restartParagraph()
    }

    func setVoice(_ voice: String?) {
        self.voice = voice
        defaults.set(voice, forKey: ReaderKeys.readAloudVoice)
        restartParagraph()
    }

    /// `forAudiobook`: one is starting and has the sound from here on.
    func stop(forAudiobook: Bool = false) {
        resumeWhenFree = false
        guard state != nil else { return }
        hush()
        let reader = reader
        self.reader = nil
        state = nil
        place = nil
        movedAt = nil
        controls.clear()
        if !forAudiobook { audio.giveBack() }
        onHoldingSound(false)
        reader?.fellSilent()
    }

    // MARK: Speaking

    /// Goes to the paragraph at `position`, and speaks it unless paused.
    private func go(_ position: Int) {
        guard var state else { return }
        hush()
        from = 0
        movedAt = now()
        state.position = position
        state.paragraph = script.paragraph(at: position)
        self.state = state
        place = Place(chapterId: state.chapterId, paragraph: state.paragraph, offset: 0)
        reader?.spoken(state.paragraph)
        speak()
    }

    /// The rest of the paragraph.
    private func speak() {
        guard let state, state.playing, !state.loading else { return }
        guard audio.take() else {
            reader?.tell(ReadAloud.soundBusy)
            return pause()
        }
        let text = script.text(at: state.position)
        utterances += 1
        current = utterances
        let rest = String(text[String.Index(utf16Offset: from, in: text)...])
        if !engine.speak(id: utterances, text: rest, language: ReadAloud.language, voice: voice, speed: speed) {
            fail(ReadAloud.noVoice)
        }
    }

    private func moveOn() {
        guard let state, let reader else { return }
        switch ReadAloud.after(position: state.position, count: state.count, nextChapterReady: reader.nextReady) {
        case .paragraph(let position):
            go(position)
        case .chapter:
            reader.readToEnd()
            openChapter { $0.openNext() }
        case .stop:
            reader.readToEnd()
            stop()
        }
    }

    private func openChapter(_ open: (any ReadAloudReader) -> Void) {
        hush()
        state?.loading = true
        if let reader { open(reader) }
    }

    /// Paused, to go on from the sentence that was being spoken.
    private func halt() {
        guard let state, state.playing else { return }
        hush()
        if !state.loading {
            from = ReadAloud.resumeOffset(in: script.text(at: state.position), heard: max(from, place?.offset ?? 0))
        }
        self.state?.playing = false
        showControls()
        reader?.fellSilent()
    }

    private func playAgain() {
        resumeWhenFree = false
        guard state?.playing == false else { return }
        onHoldingSound(true)
        state?.playing = true
        showControls()
    }

    private func restartParagraph() {
        guard let state, !state.loading else { return }
        if state.playing { go(state.position) } else { from = 0 }
    }

    private func hush() {
        guard current != nil else { return }
        current = nil
        engine.stop()
    }

    private func fail(_ message: String) {
        reader?.tell(message)
        stop()
    }

    private func showControls() {
        guard let state else { return }
        controls.show(title: state.title, series: state.series, playing: state.playing)
    }

    // MARK: Events

    private func heard(_ event: SpeechEvent) {
        switch event {
        case .reached(let id, let offset):
            if id == current { place?.offset = from + offset }
        case .finished(let id):
            guard id == current else { return }
            current = nil
            moveOn()
        case .ended(let id):
            // A call ends it too, and may be told of only after this: that is
            // a pause, not a failure.
            Task {
                try? await Task.sleep(for: failureGrace)
                if id == current { fail(ReadAloud.failed) }
            }
        }
    }

    private func sound(_ event: SpeechAudioEvent) {
        switch event {
        case .interrupted:
            let speaking = state?.playing == true
            halt()
            resumeWhenFree = resumeWhenFree || speaking
        case .interruptionEnded(let playOn):
            if resumeWhenFree && playOn { resume() }
            resumeWhenFree = false
        case .lost:
            pause()
        }
    }

    private func command(_ command: ReadAloudCommand) {
        switch command {
        case .play: resume()
        case .pause: pause()
        case .toggle: togglePlay()
        case .stop: stop()
        case .nextChapter: nextChapter()
        case .previousChapter: previousChapter()
        }
    }
}
