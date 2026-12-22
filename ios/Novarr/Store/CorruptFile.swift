import Foundation
import os

/// Puts a state file that can't be decoded out of the way instead of letting
/// the next save overwrite it: it may hold progress that was never sent, and
/// can still be looked at or recovered by hand.
enum CorruptFile {
    /// Copies kept per file, newest first.
    static let kept = 3

    private static let log = Logger(subsystem: "au.com.atomicinsights.novarr", category: "CorruptFile")

    /// Renames `url` to `<name>.corrupt-<epoch>` in the same folder and
    /// deletes all but the newest `kept` of such copies.
    static func setAside(_ url: URL, now: Date) {
        let fm = FileManager.default
        let folder = url.deletingLastPathComponent()
        let prefix = url.lastPathComponent + ".corrupt-"
        var epoch = Int(now.timeIntervalSince1970)
        // Two in the same second must not collide: a failed move would leave
        // the file to be overwritten.
        while fm.fileExists(atPath: folder.appending(path: "\(prefix)\(epoch)").path) { epoch += 1 }
        do {
            try fm.moveItem(at: url, to: folder.appending(path: "\(prefix)\(epoch)"))
            log.error("\(url.lastPathComponent, privacy: .public) could not be decoded; kept as \(prefix, privacy: .public)\(epoch, privacy: .public)")
        } catch {
            log.error("\(url.lastPathComponent, privacy: .public) could not be decoded, nor set aside: \(error.localizedDescription, privacy: .public)")
            return
        }
        let names = (try? fm.contentsOfDirectory(atPath: folder.path)) ?? []
        let epochs = names.compactMap { $0.hasPrefix(prefix) ? Int($0.dropFirst(prefix.count)) : nil }
        for old in epochs.sorted(by: >).dropFirst(kept) {
            try? fm.removeItem(at: folder.appending(path: "\(prefix)\(old)"))
        }
    }
}
