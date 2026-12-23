import Foundation
import Testing
@testable import Novarr

@Suite("Read-aloud's rules")
struct ReadAloudRulesTests {
    @Test func onlyParagraphsWithTextAreSpoken() {
        let script = ReadAloud.Script(["", "One", " \n\u{a0}", "Two", ""])
        #expect(script.count == 2)
        #expect(script.paragraph(at: 1) == 3)
        #expect(script.text(at: 0) == "One")
        // From the first on screen: it, the next with text, or the last.
        #expect(script.position(from: 0) == 0)
        #expect(script.position(from: 1) == 0)
        #expect(script.position(from: 2) == 1)
        #expect(script.position(from: 4) == 1)
        #expect(ReadAloud.Script(["", " "]).position(from: 0) == nil)
        #expect(ReadAloud.Script([]).position(from: 0) == nil)
    }

    @Test func whatComesNext() {
        #expect(ReadAloud.after(position: 0, count: 2, nextChapterReady: true) == .paragraph(1))
        #expect(ReadAloud.after(position: 1, count: 2, nextChapterReady: true) == .chapter)
        #expect(ReadAloud.after(position: 1, count: 2, nextChapterReady: false) == .stop)
    }

    @Test func aPauseGoesOnFromItsSentence() {
        let text = "Héllo 👋🏽 there. Second one here! Third?"
        let second = (text as NSString).range(of: "Second").location
        #expect(ReadAloud.resumeOffset(in: text, heard: 0) == 0)
        #expect(ReadAloud.resumeOffset(in: text, heard: 8) == 0)
        #expect(ReadAloud.resumeOffset(in: text, heard: second) == second)
        #expect(ReadAloud.resumeOffset(in: text, heard: second + 9) == second)
        #expect(ReadAloud.resumeOffset(in: text, heard: 10_000) == 0)
        #expect(ReadAloud.resumeOffset(in: "", heard: 3) == 0)
    }

    @Test func speeds() {
        #expect(ReadAloud.speeds.map(ReadAloud.speedLabel) == ["0.8×", "1×", "1.25×", "1.5×"])
        #expect(ReadAloud.validSpeed(1.25) == 1.25)
        #expect(ReadAloud.validSpeed(3) == 1)
        #expect(ReadAloud.validSpeed(nil) == 1)
    }

    @Test func aTallParagraphMovesByHalfScreens() {
        func at(_ offset: Int, height: CGFloat = 2000) -> Double? {
            ReadAloud.scrollFraction(offset: offset, length: 1000, height: height, viewport: 800)
        }
        #expect(at(0, height: 700) == nil)
        #expect(at(0) == 0)
        #expect(at(150) == 0)
        // Line at 600 of 2000: the top of the screen is 400 down.
        #expect(at(300) == 400.0 / 1200)
        #expect(at(1000) == 1)
    }

    @Test func voicesAreListedByRegionNameAndQuality() {
        let voices = [
            SpeechVoice(id: "1", name: "Samantha", region: "United States"),
            SpeechVoice(id: "2", name: "Karen", region: "Australia"),
            SpeechVoice(id: "3", name: "Karen", region: "Australia", quality: .enhanced)]
        #expect(ReadAloud.sorted(voices).map(\.id) == ["3", "2", "1"])
        #expect(voices[2].detail == "Australia · Enhanced")
    }
}

@MainActor
final class FakeSpeech: SpeechEngine {
    var onEvent: (SpeechEvent) -> Void = { _ in }
    var hasVoice = true
    private(set) var spoken: [String] = []
    private(set) var speeds: [Double] = []
    private(set) var voices: [String?] = []
    private(set) var lastId = 0
    private(set) var speaking = false

    func speak(id: Int, text: String, language: String, voice: String?, speed: Double) -> Bool {
        guard hasVoice else { return false }
        lastId = id
        spoken.append(text)
        speeds.append(speed)
        voices.append(voice)
        speaking = true
        return true
    }

    func stop() { speaking = false }

    func finish() {
        speaking = false
        onEvent(.finished(id: lastId))
    }
}

@MainActor
final class FakeSpeechAudio: SpeechAudio {
    var onEvent: (SpeechAudioEvent) -> Void = { _ in }
    var free = true
    private(set) var given = 0
    func take() -> Bool { free }
    func giveBack() { given += 1 }
}

@MainActor
final class FakeReadAloudControls: ReadAloudControlling {
    var onCommand: (ReadAloudCommand) -> Void = { _ in }
    private(set) var shown: (title: String, playing: Bool)?
    func show(title: String, series: String, playing: Bool) { shown = (title, playing) }
    func clear() { shown = nil }
}

@MainActor
private final class FakeReader: ReadAloudReader {
    var paragraphs: [Int] = []
    var ends = 0
    var silences = 0
    var messages: [String] = []
    var nextReady = false
    var previousRead = false
    var opened: [String] = []
    func spoken(_ paragraph: Int) { paragraphs.append(paragraph) }
    func readToEnd() { ends += 1 }
    func fellSilent() { silences += 1 }
    func tell(_ message: String) { messages.append(message) }
    func openNext() { opened.append("next") }
    func openPrevious() { opened.append("previous") }
}

@Suite("Reading a chapter aloud") @MainActor
struct ReadAloudModelTests {
    private let speech = FakeSpeech()
    private let audio = FakeSpeechAudio()
    private let controls = FakeReadAloudControls()
    private let reader = FakeReader()
    private let defaults = UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)")!
    private let holding = Locked<[Bool]>([])
    private let clock = Locked(ContinuousClock.now)
    private let model: ReadAloudModel

    init() {
        let clock = clock, holding = holding
        model = ReadAloudModel(engine: speech, audio: audio, controls: controls, defaults: defaults,
                               now: { clock.value }, failureGrace: .milliseconds(20))
        model.onHoldingSound = { on in holding.mutate { $0.append(on) } }
    }

    private func chapter(_ id: Int = 1, _ paragraphs: [String] = ["One.", "", "Two. More.", "Three."]) -> ReadAloudModel.Chapter {
        .init(id: id, title: "Chapter \(id)", series: "Series", paragraphs: paragraphs)
    }

    @Test func readsParagraphByParagraphAndStopsAtTheEnd() {
        model.start(reader, chapter: chapter(), paragraph: 1)
        #expect(model.state?.status == "Paragraph 2 of 3")
        #expect(model.paragraph(in: 1) == 2)
        #expect(model.paragraph(in: 9) == nil)
        speech.finish()
        #expect(speech.spoken == ["Two. More.", "Three."])
        #expect(reader.paragraphs == [2, 3])
        #expect(reader.ends == 0)
        speech.finish()
        #expect(reader.ends == 1)
        #expect(model.state == nil)
        #expect(controls.shown == nil)
        #expect(audio.given == 1)
        #expect(holding.value == [true, false])
    }

    @Test func nothingToReadDoesNotStart() {
        model.start(reader, chapter: chapter(1, ["", " "]), paragraph: 0)
        #expect(model.state == nil)
        #expect(holding.value.isEmpty)
    }

    @Test func carriesOnIntoTheNextChapter() {
        reader.nextReady = true
        model.start(reader, chapter: chapter(), paragraph: 3)
        speech.finish()
        #expect(reader.ends == 1)
        #expect(reader.opened == ["next"])
        #expect(model.state?.status == "Loading the next chapter…")
        // Paused meanwhile: it waits at the start.
        model.pause()
        model.chapterReady(reader, chapter: chapter(2, ["", "Next."]))
        #expect(model.state?.chapterId == 2)
        #expect(model.state?.status == "Paragraph 1 of 1")
        #expect(speech.spoken == ["Three."])
        model.resume()
        #expect(speech.spoken == ["Three.", "Next."])
        #expect(controls.shown?.title == "Chapter 2")
    }

    @Test func pauseAndResumeKeepTheSentence() {
        model.start(reader, chapter: chapter(), paragraph: 2)
        speech.onEvent(.reached(id: speech.lastId, offset: 6))
        #expect(model.place?.offset == 6)
        let id = speech.lastId
        model.togglePlay()
        #expect(!speech.speaking)
        #expect(controls.shown?.playing == false)
        #expect(reader.silences == 1)
        // The one stopped reports late: nothing moves.
        speech.onEvent(.ended(id: id))
        speech.onEvent(.finished(id: id))
        #expect(model.state?.position == 1)
        model.togglePlay()
        #expect(speech.spoken.last == "More.")
        // Offsets go on counting from the paragraph's start.
        speech.onEvent(.reached(id: speech.lastId, offset: 1))
        #expect(model.place?.offset == 6)
    }

    @Test func steppingAndSpeed() {
        model.start(reader, chapter: chapter(), paragraph: 2)
        model.previousParagraph()
        model.previousParagraph()
        #expect(model.state?.position == 0)
        model.nextParagraph()
        speech.onEvent(.reached(id: speech.lastId, offset: 6))
        model.setSpeed(1.5)
        #expect(speech.spoken.last == "Two. More.")
        #expect(speech.speeds.last == 1.5)
        model.setVoice("karen")
        #expect(speech.voices.last == "karen")
        model.pause()
        let said = speech.spoken.count
        model.nextParagraph()
        #expect(model.state?.position == 2)
        #expect(speech.spoken.count == said)
        // Remembered.
        let again = ReadAloudModel(engine: FakeSpeech(), audio: audio, controls: controls, defaults: defaults)
        #expect(again.speed == 1.5)
        #expect(again.voice == "karen")
    }

    @Test func aCallPausesAndPlaysOn() {
        model.start(reader, chapter: chapter(), paragraph: 0)
        audio.onEvent(.interrupted)
        #expect(model.state?.playing == false)
        audio.onEvent(.interruptionEnded(resume: true))
        #expect(model.state?.playing == true)
        audio.onEvent(.interrupted)
        audio.onEvent(.interruptionEnded(resume: false))
        audio.onEvent(.interruptionEnded(resume: true))
        #expect(model.state?.playing == false)
        // Paused by hand before the call: it stays so.
        audio.onEvent(.interrupted)
        audio.onEvent(.interruptionEnded(resume: true))
        #expect(model.state?.playing == false)
        model.resume()
        audio.onEvent(.lost)
        #expect(model.state?.playing == false)
    }

    @Test func problemsAreTold() async throws {
        speech.hasVoice = false
        model.start(reader, chapter: chapter(), paragraph: 0)
        #expect(model.state == nil)
        #expect(reader.messages == [ReadAloud.noVoice])

        speech.hasVoice = true
        audio.free = false
        model.start(reader, chapter: chapter(), paragraph: 0)
        #expect(model.state?.playing == false)
        #expect(reader.messages.last == ReadAloud.soundBusy)

        audio.free = true
        model.resume()
        // Ended by a call that is told of just after: a pause.
        speech.onEvent(.ended(id: speech.lastId))
        audio.onEvent(.interrupted)
        try await Task.sleep(for: .milliseconds(60))
        #expect(model.state?.playing == false)
        audio.onEvent(.interruptionEnded(resume: true))
        // Ended by itself: a failure.
        speech.onEvent(.ended(id: speech.lastId))
        try await Task.sleep(for: .milliseconds(200))
        #expect(model.state == nil)
        #expect(reader.messages.last == ReadAloud.failed)
    }

    @Test func theLockScreenMovesByChapter() {
        reader.nextReady = true
        model.start(reader, chapter: chapter(), paragraph: 3)
        controls.onCommand(.previousChapter)
        #expect(model.state?.position == 0)
        controls.onCommand(.pause)
        controls.onCommand(.nextChapter)
        #expect(reader.opened == ["next"])
        #expect(model.state?.playing == true)
        // Skipped, not read to its end here (the reader has its own rule for moving on).
        #expect(reader.ends == 0)
        model.chapterReady(reader, chapter: chapter(2))
        reader.previousRead = true
        controls.onCommand(.previousChapter)
        #expect(reader.opened == ["next", "previous"])
        controls.onCommand(.stop)
        #expect(model.state == nil)
    }

    @Test func thePlaceIsTheVoicesWhileItSpeaks() {
        model.start(reader, chapter: chapter(), paragraph: 0)
        clock.mutate { $0 += .seconds(60) }
        #expect(model.keepsPlace(reader))
        #expect(!model.keepsPlace(FakeReader()))
        model.pause()
        #expect(!model.keepsPlace(reader))
        model.nextParagraph()
        #expect(model.keepsPlace(reader))
        clock.mutate { $0 += .seconds(2) }
        #expect(!model.keepsPlace(reader))
    }

    @Test func anotherReaderTakesOver() {
        model.start(reader, chapter: chapter(), paragraph: 0)
        let other = FakeReader()
        model.adopt(other, chapterId: 7)
        #expect(model.isReading(reader))
        model.adopt(other, chapterId: 1)
        model.leave(reader)
        #expect(model.isReading(other))
        model.leave(other)
        #expect(model.state == nil)
    }
}

/// The text reader with it, against a stub server.
@Suite("The reader reads aloud") @MainActor
struct ReaderReadAloudTests {
    private let speech = FakeSpeech()

    /// Chapters 5 to 7 of series 2, ten paragraphs each; 7's next isn't downloaded.
    private func makeApp() -> (AppModel, Locked<[String]>) {
        let sent = Locked<[String]>([])
        let (base, session) = StubURLProtocol.register { request, body in
            let path = request.url?.path ?? ""
            if request.httpMethod == "POST" {
                let json = body.flatMap { try? JSONSerialization.jsonObject(with: $0) } as? [String: Any]
                let read = json?["read"] as? Bool == true ? " read" : ""
                sent.mutate { $0.append("\(path.split(separator: "/").first { Int($0) != nil } ?? "") \(json?["progress"] ?? "")\(read)") }
                return (200, Data("{}".utf8))
            }
            for id in [5, 6, 7] where path.hasSuffix("/chapters/\(id)") {
                let paragraphs = (0..<10).map { "\"c\(id)p\($0)\"" }.joined(separator: ",")
                return (200, Data(#"{"chapter": {"id": \#(id), "novel_id": 2, "label": "Chapter \#(id)", "read_progress": \#(id == 6 ? 50 : 0), "paragraphs": [\#(paragraphs)], "prev": {"id": \#(id - 1), "label": "p"}, "next": {"id": \#(id + 1), "label": "n", "downloaded": \#(id != 7)}}}"#.utf8))
            }
            return (404, Data("{}".utf8))
        }
        let id = UUID().uuidString
        let defaults = UserDefaults(suiteName: "novarr-tests-\(id)") ?? .standard
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let model = ReadAloudModel(engine: speech, audio: FakeSpeechAudio(), controls: FakeReadAloudControls(), defaults: defaults)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false, readAloud: model)
        return (app, sent)
    }

    private func eventually(_ what: Comment, _ condition: @MainActor () async -> Bool) async throws {
        let deadline = ContinuousClock.now + .seconds(5)
        while !(await condition()) {
            if ContinuousClock.now > deadline {
                Issue.record("Timed out waiting for \(what)")
                return
            }
            try await Task.sleep(for: .milliseconds(10))
        }
    }

    private func open(_ app: AppModel) async -> ReaderModel {
        let reader = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await reader.load(app: app)
        reader.isTracking = true
        return reader
    }

    @Test func keepsThePositionAndGoesOnIntoTheNextChapter() async throws {
        let (app, sent) = makeApp()
        let reader = await open(app)
        reader.scrolled(toParagraph: 7, app: app)
        reader.readAloud(app: app)
        #expect(speech.spoken == ["c5p7"])
        speech.finish()
        #expect(reader.shownProgress == 89)
        // What the screen shows around the paragraph doesn't move the place back.
        reader.scrolled(toParagraph: 4, app: app)
        #expect(reader.shownProgress == 89)
        speech.finish()
        speech.finish()
        try await eventually("chapter 6") { speech.spoken.last == "c6p0" }
        #expect(reader.chapterId == 6)
        // From its start, although half of it was read before; tracked with no view to turn that on.
        #expect(reader.anchorOffset == 0)
        speech.finish()
        #expect(reader.shownProgress == 11)
        try await eventually("chapter 5 marked read") { sent.value.contains("5 100 read") }
        #expect(app.readAloud.isReading(reader))
    }

    @Test func stopsWhereTheServerHasNoMore() async throws {
        let (app, sent) = makeApp()
        let reader = await open(app)
        await reader.jump(toChapter: 7, app: app)
        reader.isTracking = true
        reader.scrolled(toParagraph: 9, app: app)
        reader.readAloud(app: app)
        speech.finish()
        #expect(app.readAloud.state == nil)
        #expect(reader.chapterId == 7)
        try await eventually("chapter 7 marked read") { sent.value.contains("7 100 read") }
        // The screen settling there says nothing lower after that.
        reader.scrolled(toParagraph: 4, app: app)
        #expect(reader.shownProgress == 100)
    }

    @Test func whatEndedInTheBackgroundIsShownOnReturn() async {
        let (app, _) = makeApp()
        let reader = await open(app)
        reader.readAloud(app: app)
        reader.enteredBackground()
        speech.finish()
        #expect(reader.scrollRequest == nil)
        app.readAloud.stop()
        #expect(reader.scrollRequest?.index == 1)
    }

    @Test func anotherChapterOpenedByHandEndsIt() async {
        let (app, _) = makeApp()
        let reader = await open(app)
        reader.readAloud(app: app)
        #expect(app.readAloud.isReading(reader))
        await reader.jump(toChapter: 6, app: app)
        #expect(app.readAloud.state == nil)
        #expect(!speech.speaking)
    }

    @Test func aChapterThatCannotBeOpenedEndsIt() async throws {
        let (app, _) = makeApp()
        let reader = await open(app)
        reader.readAloud(app: app)
        // "Previous" goes back only through chapters read aloud: 4 is not one.
        app.readAloud.previousChapter()
        #expect(reader.chapterId == 5)
        reader.aloud.chaptersRead = [4]
        app.readAloud.previousChapter()
        try await eventually("the end of it") { app.readAloud.state == nil }
        #expect(reader.chapterId == 4)
    }

    @Test func anAudiobookThatStartsEndsIt() async {
        let (app, _) = makeApp()
        let reader = await open(app)
        reader.readAloud(app: app)
        app.listening.onStart()
        #expect(app.readAloud.state == nil)
    }
}

/// The system's own voice.
@Suite("The system's voice", .serialized) @MainActor
struct SystemSpeechTests {
    @Test func itSpeaksReportsAndFinishes() async throws {
        let engine = SystemSpeechEngine()
        let events = Locked<[SpeechEvent]>([])
        engine.onEvent = { event in events.mutate { $0.append(event) } }
        #expect(!(await SystemSpeechEngine.voices("en")).isEmpty)
        #expect(!engine.speak(id: 1, text: "x", language: "tlh", voice: nil, speed: 1))
        try #require(engine.speak(id: 2, text: "One two.", language: "en", voice: "gone", speed: 1.5))
        for _ in 0..<400 where !events.value.contains(.finished(id: 2)) { try await Task.sleep(for: .milliseconds(25)) }
        #expect(events.value.contains(.reached(id: 2, offset: 4)))
        #expect(events.value.last == .finished(id: 2))
        // Punctuation alone (a scene break) must end too.
        try #require(engine.speak(id: 3, text: "* * *", language: "en", voice: nil, speed: 1))
        for _ in 0..<400 where !events.value.contains(.finished(id: 3)) { try await Task.sleep(for: .milliseconds(25)) }
        #expect(events.value.last == .finished(id: 3))
        engine.stop()
    }
}
