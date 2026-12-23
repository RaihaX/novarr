import AVFoundation
import os

/// The voice under `ReadAloudModel`, behind a protocol so its logic can be
/// tested with a fake.
@MainActor
protocol SpeechEngine: AnyObject {
    var onEvent: (SpeechEvent) -> Void { get set }

    /// Speaks `text`. `voice` is a `SpeechVoice.id`; nil, or one that is no
    /// longer installed: the system's default for `language`. False when there is no voice for it.
    func speak(id: Int, text: String, language: String, voice: String?, speed: Double) -> Bool

    /// Falls silent at once. What was being said may still report (`SpeechEvent.ended`).
    func stop()
}

/// What became of the text last given to `speak`, by the id it was given.
enum SpeechEvent: Equatable {
    /// The voice is at this UTF-16 offset of the text.
    case reached(id: Int, offset: Int)
    case finished(id: Int)
    /// It ended without being finished.
    case ended(id: Int)
}

/// `AVSpeechSynthesizer`, which works without a connection.
@MainActor
final class SystemSpeechEngine: NSObject, SpeechEngine {
    var onEvent: (SpeechEvent) -> Void = { _ in }
    private var synthesizer: AVSpeechSynthesizer?

    /// The utterance with the id its events are told by.
    private final class Utterance: AVSpeechUtterance {
        nonisolated(unsafe) var id = 0
    }

    func speak(id: Int, text: String, language: String, voice: String?, speed: Double) -> Bool {
        guard let voice = voice.flatMap(AVSpeechSynthesisVoice.init(identifier:)) ?? Self.defaultVoice(language) else { return false }
        let utterance = Utterance(string: text)
        utterance.id = id
        utterance.voice = voice
        utterance.rate = Self.rate(speed)
        let synthesizer = synthesizer ?? make()
        synthesizer.speak(utterance)
        return true
    }

    func stop() {
        // Let go of rather than used again: after a call, or when the
        // system's audio was restarted, an old one can stay silent.
        synthesizer?.stopSpeaking(at: .immediate)
        synthesizer = nil
    }

    private func make() -> AVSpeechSynthesizer {
        let made = AVSpeechSynthesizer()
        made.delegate = self
        synthesizer = made
        return made
    }

    /// The system's rate for the website's speeds. Its scale isn't a multiple
    /// of the normal rate (0.5): these were measured, as the time the same
    /// text takes (0.75, half as much again, is some 2.5 times as fast).
    static func rate(_ speed: Double) -> Float {
        switch speed {
        case 0.8: 0.32
        case 1.25: 0.545
        case 1.5: 0.585
        default: AVSpeechUtteranceDefaultSpeechRate
        }
    }

    /// The voice chosen in the system's settings for the reader's own kind of
    /// the language ("en-AU"), else for the language at large.
    private static func defaultVoice(_ language: String) -> AVSpeechSynthesisVoice? {
        let own = AVSpeechSynthesisVoice.currentLanguageCode()
        let codes = isSame(own, language) ? [own, language] : [language]
        return codes.lazy.compactMap(AVSpeechSynthesisVoice.init(language:)).first
            ?? AVSpeechSynthesisVoice.speechVoices().first { isSame($0.language, language) }
    }

    nonisolated private static func isSame(_ code: String, _ language: String) -> Bool {
        code == language || code.hasPrefix(language + "-")
    }

    /// The installed voices for `language`, without the joke ones. Off the
    /// main thread: the first look-up can take a while.
    nonisolated static func voices(_ language: String) async -> [SpeechVoice] {
        let voices = AVSpeechSynthesisVoice.speechVoices().filter {
            isSame($0.language, language) && !$0.voiceTraits.contains(.isNoveltyVoice)
        }
        return ReadAloud.sorted(voices.map { voice in
            let region = Locale(identifier: voice.language).region?.identifier
            let quality: SpeechVoice.Quality = switch voice.quality {
            case .premium: .premium
            case .enhanced: .enhanced
            default: .standard
            }
            return SpeechVoice(id: voice.identifier, name: voice.name,
                               region: region.flatMap { Locale(identifier: "en").localizedString(forRegionCode: $0) } ?? voice.language,
                               quality: quality)
        })
    }

    nonisolated private func tell(_ utterance: AVSpeechUtterance, _ event: (Int) -> SpeechEvent) {
        guard let id = (utterance as? Utterance)?.id else { return }
        let event = event(id)
        // In the order they came, whatever thread that was on.
        DispatchQueue.main.async { MainActor.assumeIsolated { self.onEvent(event) } }
    }
}

extension SystemSpeechEngine: AVSpeechSynthesizerDelegate {
    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, willSpeakRangeOfSpeechString characterRange: NSRange,
                                       utterance: AVSpeechUtterance) {
        tell(utterance) { .reached(id: $0, offset: characterRange.location) }
    }

    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didFinish utterance: AVSpeechUtterance) {
        tell(utterance) { .finished(id: $0) }
    }

    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didCancel utterance: AVSpeechUtterance) {
        tell(utterance) { .ended(id: $0) }
    }
}

/// The device's sound, as read-aloud needs it.
@MainActor
protocol SpeechAudio: AnyObject {
    var onEvent: (SpeechAudioEvent) -> Void { get set }
    /// Takes the sound for speech; false when something else (a call) won't let go of it.
    func take() -> Bool
    /// Done with it: other apps' music may play on.
    func giveBack()
}

enum SpeechAudioEvent: Equatable {
    /// A call, or another app's sound.
    case interrupted
    /// That is over; `resume`: the system says playing on is right.
    case interruptionEnded(resume: Bool)
    /// Headphones were unplugged, or the system's audio was restarted.
    case lost
}

/// The app's audio session, set as the audiobook player sets it, so going
/// from one to the other changes nothing about where the sound comes out.
@MainActor
final class SystemSpeechAudio: SpeechAudio {
    var onEvent: (SpeechAudioEvent) -> Void = { _ in }
    private var observing = false
    private let log = Logger(subsystem: "au.com.atomicinsights.novarr", category: "ReadAloud")

    func take() -> Bool {
        observe()
        let session = AVAudioSession.sharedInstance()
        do {
            try session.setCategory(.playback, mode: .spokenAudio, policy: .longFormAudio)
            try session.setActive(true)
            return true
        } catch {
            log.error("Audio session: \(error.localizedDescription, privacy: .public)")
            return false
        }
    }

    func giveBack() {
        try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
    }

    /// For as long as the app runs, like the one read-aloud it serves.
    private func observe() {
        guard !observing else { return }
        observing = true
        on(AVAudioSession.interruptionNotification) { info in
            switch (info?[AVAudioSessionInterruptionTypeKey] as? UInt).flatMap(AVAudioSession.InterruptionType.init) {
            case .began: return .interrupted
            case .ended:
                let options = AVAudioSession.InterruptionOptions(rawValue: info?[AVAudioSessionInterruptionOptionKey] as? UInt ?? 0)
                return .interruptionEnded(resume: options.contains(.shouldResume))
            default: return nil
            }
        }
        on(AVAudioSession.routeChangeNotification) { info in
            let reason = (info?[AVAudioSessionRouteChangeReasonKey] as? UInt).flatMap(AVAudioSession.RouteChangeReason.init)
            return reason == .oldDeviceUnavailable ? .lost : nil
        }
        on(AVAudioSession.mediaServicesWereResetNotification) { _ in .lost }
    }

    private func on(_ name: Notification.Name, _ event: @escaping @Sendable ([AnyHashable: Any]?) -> SpeechAudioEvent?) {
        _ = NotificationCenter.default.addObserver(forName: name, object: nil, queue: .main) { [weak self] note in
            guard let event = event(note.userInfo) else { return }
            MainActor.assumeIsolated { self?.onEvent(event) }
        }
    }
}
