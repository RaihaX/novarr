import CoreGraphics
import Foundation
import Testing
@testable import Novarr

/// The player's Big button mode: its words, its press rule and its preference (android BigButtonTest.kt).
@Suite("Big button")
struct BigButtonTests {
    @Test func stateSaysWhatThePlayerDoesAndLoadingWins() {
        #expect(BigButton.state(playing: true, buffering: false) == "Playing")
        #expect(BigButton.state(playing: false, buffering: false) == "Paused")
        #expect(BigButton.state(playing: true, buffering: true) == "Loading…")
        #expect(BigButton.state(playing: false, buffering: true) == "Loading…")
    }

    @Test func hintAndActionSayWhatATapDoes() {
        #expect(BigButton.hint(playing: true) == "Tap anywhere to pause")
        #expect(BigButton.hint(playing: false) == "Tap anywhere to play")
        #expect(BigButton.action(playing: true) == "Pause")
        #expect(BigButton.action(playing: false) == "Play")
    }

    @Test func clockShowsElapsedAndWhatIsLeft() {
        #expect(BigButton.clock(elapsedMs: 754_000, lengthMs: 1_255_000) == "12:34 · -8:21")
        #expect(BigButton.clock(elapsedMs: 0, lengthMs: 2_700_000) == "0:00 · -45:00")
        #expect(BigButton.clock(elapsedMs: 3_723_000, lengthMs: 3_780_000) == "1:02:03 · -0:57")
    }

    @Test func clockNeverShowsANegativeRemainder() {
        #expect(BigButton.clock(elapsedMs: 600_000, lengthMs: 300_000) == "10:00 · -0:00")
        #expect(BigButton.clock(elapsedMs: -5_000, lengthMs: 0) == "0:00 · -0:00")
    }

    @Test func theMenuItemSaysWhatTheModeDoes() {
        #expect(BigButton.menuLabel == "Big button")
        #expect(BigButton.menuSupport == "The whole screen plays and pauses")
    }

    @Test func aHintStandsInForTheLeaveLabel() {
        #expect(BigButton.leaveLabel(hinting: false) == "Hold to leave big button")
        #expect(BigButton.leaveLabel(hinting: true) == "Keep holding to leave")
    }

    @Test func aPressMayDriftButASwipeIsNotOne() {
        var press = BigButton.Press(start: CGPoint(x: 100, y: 100))
        press.move(to: CGPoint(x: 140, y: 130)) // 50 points
        #expect(!press.isSwipe)
        press.move(to: CGPoint(x: 100, y: 157))
        #expect(press.isSwipe)
        // Back where it began: still a swipe.
        press.move(to: CGPoint(x: 100, y: 100))
        #expect(press.isSwipe)
    }

    @Test func bigButtonIsOffByDefaultAndKept() throws {
        let defaults = try #require(UserDefaults(suiteName: "bigbutton-\(UUID().uuidString)"))
        #expect(!ListeningPrefs().bigButton)
        #expect(!ListeningPrefs.load(defaults).bigButton)
        var prefs = ListeningPrefs()
        prefs.bigButton = true
        prefs.save(defaults)
        #expect(ListeningPrefs.load(defaults).bigButton)
    }
}
