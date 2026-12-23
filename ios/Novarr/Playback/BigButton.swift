import CoreGraphics
import Foundation

/// The words and the press rule of the player's Big button mode, pure: the
/// whole screen is one play / pause button, read at arm's length, so each
/// line says what the screen is doing and what a tap does.
/// Mirrors android domain/BigButton.kt (without its Back rule: iOS has no Back button).
enum BigButton {
    /// What the player is doing; loading wins, as a tap then does not change what is heard at once.
    static func state(playing: Bool, buffering: Bool) -> String {
        if buffering { return "Loading…" }
        return playing ? "Playing" : "Paused"
    }

    /// What a tap anywhere does.
    static func hint(playing: Bool) -> String { playing ? "Tap anywhere to pause" : "Tap anywhere to play" }

    /// The tap target's action for VoiceOver.
    static func action(playing: Bool) -> String { playing ? "Pause" : "Play" }

    /// The player menu's switch and its supporting line.
    static let menuLabel = "Big button"
    static let menuSupport = "The whole screen plays and pauses"

    /// The leave control's label, and the hint that stands in for it for `hintSeconds` after a short tap.
    static let keepHolding = "Keep holding to leave"
    static let hintSeconds = 2.0
    static func leaveLabel(hinting: Bool) -> String { hinting ? keepHolding : "Hold to leave big button" }
    static let leaveAction = "Leave big button mode"

    /// "12:34 · -8:21": where the chapter is, and what is left of it (never a negative remainder).
    static func clock(elapsedMs: Int64, lengthMs: Int64) -> String {
        let elapsed = max(elapsedMs, 0)
        return "\(ListeningSync.clock(elapsed)) · -\(ListeningSync.clock(max(lengthMs - elapsed, 0)))"
    }

    /// How far a finger may drift during a press and still count as one.
    static let pressDrift: CGFloat = 56

    /// One touch on the screen: a press made without looking drifts a little
    /// and still counts; a hand sliding across (even back to where it began) does not play or pause.
    struct Press: Equatable {
        let start: CGPoint
        private(set) var isSwipe = false

        init(start: CGPoint) { self.start = start }

        mutating func move(to point: CGPoint) {
            if hypot(point.x - start.x, point.y - start.y) > BigButton.pressDrift { isSwipe = true }
        }
    }
}
