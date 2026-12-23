import MediaPlayer

/// Read-aloud on the lock screen, in Control Centre and on a headset: the
/// chapter and its series, play, pause, stop, and previous / next chapter (as
/// on the website). It sits beside the audiobook player's `RemoteControls`,
/// which stands back meanwhile (`RemoteControls.yielded`).
@MainActor
protocol ReadAloudControlling: AnyObject {
    var onCommand: (ReadAloudCommand) -> Void { get set }
    func show(title: String, series: String, playing: Bool)
    func clear()
}

enum ReadAloudCommand: Equatable { case play, pause, toggle, stop, nextChapter, previousChapter }

@MainActor
final class ReadAloudControls: ReadAloudControlling {
    var onCommand: (ReadAloudCommand) -> Void = { _ in }
    private var registered = false
    /// Read-aloud is on; otherwise the commands are the audiobook player's.
    private var active = false

    func show(title: String, series: String, playing: Bool) {
        register()
        let center = MPRemoteCommandCenter.shared()
        if !active {
            active = true
            for command in Self.audiobookOnly(center) { command.isEnabled = false }
            for (command, _) in Self.commands(center) { command.isEnabled = true }
        }
        var info: [String: Any] = [
            MPMediaItemPropertyTitle: title,
            MPNowPlayingInfoPropertyPlaybackRate: playing ? 1.0 : 0.0,
            MPNowPlayingInfoPropertyMediaType: MPNowPlayingInfoMediaType.audio.rawValue,
        ]
        if !series.isEmpty {
            info[MPMediaItemPropertyArtist] = series
            info[MPMediaItemPropertyAlbumTitle] = series
        }
        MPNowPlayingInfoCenter.default().nowPlayingInfo = info
        MPNowPlayingInfoCenter.default().playbackState = playing ? .playing : .paused
    }

    func clear() {
        guard active else { return }
        active = false
        for (command, _) in Self.commands(MPRemoteCommandCenter.shared()) { command.isEnabled = false }
        MPNowPlayingInfoCenter.default().nowPlayingInfo = nil
        MPNowPlayingInfoCenter.default().playbackState = .stopped
    }

    private func register() {
        guard !registered else { return }
        registered = true
        for (command, action) in Self.commands(MPRemoteCommandCenter.shared()) {
            command.addTarget { [weak self] _ in
                if let self, self.active { self.onCommand(action) }
                return .success
            }
        }
    }

    private static func commands(_ center: MPRemoteCommandCenter) -> [(MPRemoteCommand, ReadAloudCommand)] {
        [(center.playCommand, .play), (center.pauseCommand, .pause), (center.togglePlayPauseCommand, .toggle),
         (center.stopCommand, .stop), (center.nextTrackCommand, .nextChapter), (center.previousTrackCommand, .previousChapter)]
    }

    private static func audiobookOnly(_ center: MPRemoteCommandCenter) -> [MPRemoteCommand] {
        [center.skipForwardCommand, center.skipBackwardCommand, center.changePlaybackPositionCommand]
    }
}
